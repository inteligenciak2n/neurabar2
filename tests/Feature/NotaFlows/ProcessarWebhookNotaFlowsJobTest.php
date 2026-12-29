<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AcompanharTransferenciaNotaFlowsAction;
use App\Actions\NotaFlows\EnviarCertificadoNotaFlowsAction;
use App\Actions\NotaFlows\RegistrarAlertaCertificadoAction;
use App\Actions\NotaFlows\SincronizarFiscalNoteAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\FiscalNoteEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\NotaFlowsWebhookEstado;
use App\Enums\NotaFlowsWebhookEventoStatus;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Jobs\NotaFlows\ProcessarWebhookNotaFlowsJob;
use App\Models\Fiscal\FiscalNote;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\NotaFlowsWebhookEvento;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Processamento de eventos, contexto do venue e certificado (T6.6, D5, D11, D13, D14).
 *
 * Referência do plano: ProcessarWebhookNotaFlowsJobTest.
 */
class ProcessarWebhookNotaFlowsJobTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    private const SEGREDO = 'SEGREDO-PROCESSAR-XYZ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function assinar(string $corpo, string $segredo = self::SEGREDO, ?int $agora = null): string
    {
        $agora ??= time();

        return sprintf('t=%d,v1=%s', $agora, hash_hmac('sha256', $agora.'.'.$corpo, $segredo));
    }

    private function postWebhook(string $url, string $corpo, string $segredo = self::SEGREDO): TestResponse
    {
        return $this->call('POST', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_NOTAFLOWS_ASSINATURA' => $this->assinar($corpo, $segredo),
        ], $corpo);
    }

    private function urlVinculo(NotaFlowsOrganizacao $vinculo): string
    {
        return route('api.notaflows.webhooks.vinculo', ['vinculo' => (string) $vinculo->id]);
    }

    private function urlTransferencia(NotaFlowsTransferencia $transferencia): string
    {
        return route('api.notaflows.webhooks.transferencia', ['transferencia' => (string) $transferencia->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarEvento(array $overrides = []): NotaFlowsWebhookEvento
    {
        $evento = new NotaFlowsWebhookEvento;
        $evento->forceFill(array_merge([
            'origem_tipo' => 'vinculo',
            'origem_id' => (string) Str::uuid(),
            'evento' => 'nota.autorizada',
            'referencia' => (string) Str::uuid(),
            'dedup_hash' => hash('sha256', (string) Str::uuid()),
            'status' => NotaFlowsWebhookEventoStatus::Recebido,
            'tentativas' => 0,
            'recebido_em' => now(),
        ], $overrides));
        $evento->save();

        return $evento->refresh();
    }

    private function vincularWebhook(Venue $venue): NotaFlowsOrganizacao
    {
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $vinculo->forceFill([
            'webhook_segredo' => self::SEGREDO,
            'webhook_estado' => NotaFlowsWebhookEstado::Ativo,
            'webhook_referencia' => (string) Str::uuid(),
        ])->save();

        return $vinculo->refresh();
    }

    /**
     * @param  array<string, mixed>  $extras
     */
    private function responderAutorizada(string $referencia, array $extras = []): void
    {
        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => array_merge([
                'referencia' => $referencia,
                'estado' => 'autorizada',
                'ambiente' => 'homologacao',
                'chave_acesso' => str_repeat('6', 44),
                'numero' => 9,
                'protocolo' => '135240000000009',
                'codigo_status' => 100,
                'documentos' => ['xml' => true, 'pdf' => true],
            ], $extras),
        ]));
    }

    public function test_dispatch_sincrono_preserva_contexto_da_requisicao(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $operationalA = app('operational_connection');
        $tenantA = app('tenant');

        $venueB = Venue::factory()->create(['tax_id' => '88.777.666/0001-55', 'active' => true]);
        $vinculoB = NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo(self::SEGREDO)->create([
            'venue_id' => $venueB->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-B',
        ]);

        app()->instance('tenant', $venueB);
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $referencia = (string) Str::uuid();
        $this->criarNota($venueB, $atendimentoB, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);
        app()->instance('tenant', $tenantA);

        $this->responderAutorizada($referencia);
        $evento = $this->criarEvento([
            'origem_id' => (string) $vinculoB->id,
            'referencia' => $referencia,
        ]);

        ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);

        $this->assertSame($tenantA->id, app('tenant')->id);
        $this->assertSame($operationalA, app('operational_connection'));

        $nota = FiscalNote::withoutGlobalScopes()->where('referencia', $referencia)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->estado);
        $this->assertSame(NotaFlowsWebhookEventoStatus::Processado, $evento->fresh()->status);
    }

    public function test_dispatch_sincrono_que_falha_preserva_contexto(): void
    {
        $venueA = $this->criarVenueComFiscal();
        $operationalA = app('operational_connection');
        $tenantA = app('tenant');

        $venueB = Venue::factory()->create(['tax_id' => '88.777.666/0001-55', 'active' => true]);
        $vinculoB = NotaFlowsOrganizacao::factory()->ativo()->comWebhookAtivo(self::SEGREDO)->create([
            'venue_id' => $venueB->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => 'SEGREDO-B',
        ]);

        app()->instance('tenant', $venueB);
        $atendimentoB = $this->criarComandaFechadaPaga($venueB);
        $referencia = (string) Str::uuid();
        $this->criarNota($venueB, $atendimentoB, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);
        app()->instance('tenant', $tenantA);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        $evento = $this->criarEvento([
            'origem_id' => (string) $vinculoB->id,
            'referencia' => $referencia,
        ]);

        try {
            ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $this->assertSame($tenantA->id, app('tenant')->id);
        $this->assertSame($operationalA, app('operational_connection'));
        $this->assertSame(1, $evento->fresh()->tentativas);
    }

    public function test_entrega_duplicada_nao_reaplica(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = $this->vincularWebhook($venue);
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);

        $this->responderAutorizada($referencia);
        $corpo = json_encode(['evento' => 'nota.autorizada', 'referencia' => $referencia], JSON_THROW_ON_ERROR);

        $this->postWebhook($this->urlVinculo($vinculo), $corpo)->assertStatus(202);
        $this->postWebhook($this->urlVinculo($vinculo), $corpo)->assertStatus(200);

        $gets = array_values(array_filter(
            $this->fake->requisicoes(),
            static fn (array $r): bool => $r['metodo'] === 'GET' && $r['caminho'] === '/v1/nfce/'.$referencia,
        ));
        $this->assertCount(1, $gets);
        $this->assertSame(1, NotaFlowsWebhookEvento::query()->count());
        $this->assertSame(FiscalNoteEstado::Autorizada, FiscalNote::withoutGlobalScopes()->where('referencia', $referencia)->firstOrFail()->estado);
    }

    public function test_certificado_vencendo_marca_alerta(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = $this->vincularWebhook($venue);
        $corpo = json_encode([
            'evento' => 'certificado.vencendo',
            'dados' => ['valido_ate' => '2027-01-31'],
        ], JSON_THROW_ON_ERROR);

        $this->postWebhook($this->urlVinculo($vinculo), $corpo)->assertStatus(202);

        $settings = VenueFiscalSettings::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertNotNull($settings->certificado_alerta_vencimento_em);
        $this->assertSame('2027-01-31', $settings->certificado_valido_ate?->toDateString());

        $certificadoUuid = (string) Str::uuid();
        $this->fake->responder('POST', '/v1/certificados', new NotaFlowsResposta(201, [
            'dados' => [
                'referencia' => $certificadoUuid,
                'titular_cnpj' => '11222333000181',
                'valido_ate' => '2028-01-31',
                'estado' => 'ativo',
            ],
        ]));

        app(EnviarCertificadoNotaFlowsAction::class)->execute($venue, 'PFX-CONTEUDO-SMOKE', 'senha');

        $settings->refresh();
        $this->assertNull($settings->certificado_alerta_vencimento_em);
        $this->assertSame('2028-01-31', $settings->certificado_valido_ate?->toDateString());
    }

    public function test_evento_transferencia_aciona_acompanhar_e_retomada_fora_do_lock(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Evento Transfer',
            'tax_id' => '11.222.333/0001-81',
            'active' => true,
        ]);
        $owner = User::factory()->create([
            'name' => 'Titular Evento',
            'email' => 'owner-'.Str::lower(Str::random(8)).'@example.com',
        ]);
        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        $transferencia = NotaFlowsTransferencia::factory()->concluida()->create([
            'venue_id' => $venue->id,
            'transferencia_uuid' => (string) Str::uuid(),
            'retomada_em' => null,
            'proxima_consulta_em' => now()->addHour(),
        ]);
        $transferencia->forceFill([
            'webhook_habilitado' => true,
            'webhook_segredo' => 'SEGREDO-TRANSF',
        ])->save();

        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $fakeInterno = new FakeNotaFlowsClient;
        $fakeInterno->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [[
                'uuid' => $organizacaoUuid,
                'nome' => 'Bar Evento Transfer',
                'documento' => '11222333000181',
                'estado' => 'ativa',
            ]],
            'proximo_apos_id' => null,
        ]));
        $fakeInterno->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => 'SEGREDO-CRED-EVENTO'],
        ]));

        $espiao = new class($fakeInterno, $venue) implements NotaFlowsContract
        {
            public ?bool $lockLivreDuranteRetomar = null;

            public function __construct(
                private readonly NotaFlowsContract $interno,
                private readonly Venue $venue,
            ) {}

            public function status(): array
            {
                return $this->interno->status();
            }

            public function listarOrganizacoesDoRevendedor(): array
            {
                return $this->interno->listarOrganizacoesDoRevendedor();
            }

            public function baixar(NotaFlowsPrincipal $principal, string $caminho, array $tiposAceitos, int $maxBytes): NotaFlowsArquivo
            {
                return $this->interno->baixar($principal, $caminho, $tiposAceitos, $maxBytes);
            }

            public function enviar(
                NotaFlowsPrincipal $principal,
                string $metodo,
                string $caminho,
                array $corpo = [],
                ?string $chaveIdempotencia = null,
                array $consulta = [],
                array $multipart = [],
            ): NotaFlowsResposta {
                if ($caminho === '/v1/revendedor/organizacoes' && $this->lockLivreDuranteRetomar === null) {
                    $lock = Cache::lock('notaflows:transferencia:'.$this->venue->id, 60);

                    if ($lock->get()) {
                        $this->lockLivreDuranteRetomar = true;
                        $lock->release();
                    } else {
                        $this->lockLivreDuranteRetomar = false;
                    }
                }

                return $this->interno->enviar($principal, $metodo, $caminho, $corpo, $chaveIdempotencia, $consulta, $multipart);
            }
        };

        $this->app->instance(NotaFlowsContract::class, $espiao);

        $corpo = json_encode(['evento' => 'transferencia.concluida'], JSON_THROW_ON_ERROR);

        $this->postWebhook($this->urlTransferencia($transferencia), $corpo, 'SEGREDO-TRANSF')
            ->assertStatus(202);

        $this->assertTrue($espiao->lockLivreDuranteRetomar, 'Retomar ocorreu com o lock de transferência ainda adquirido.');

        $atual = $transferencia->fresh();
        $this->assertNotNull($atual->retomada_em);
        $this->assertNull($atual->venue_aberta_id);

        $evento = NotaFlowsWebhookEvento::query()->firstOrFail();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Processado, $evento->status);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
    }

    public function test_webhook_antes_da_referencia_local_reprocessa(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();

        $evento = $this->criarEvento([
            'origem_id' => (string) $vinculo->id,
            'referencia' => $referencia,
        ]);

        ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);

        $this->assertSame(NotaFlowsWebhookEventoStatus::Recebido, $evento->fresh()->status);
        $this->assertSame(1, $evento->fresh()->tentativas);
        $this->assertSame([], $this->fake->requisicoes());

        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);
        $this->responderAutorizada($referencia);

        ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);

        $this->assertSame(NotaFlowsWebhookEventoStatus::Processado, $evento->fresh()->status);
        $nota = FiscalNote::withoutGlobalScopes()->where('referencia', $referencia)->firstOrFail();
        $this->assertSame(FiscalNoteEstado::Autorizada, $nota->estado);
    }

    public function test_releases_ate_quatro_e_depois_ignora_nota_desconhecida(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $referencia = (string) Str::uuid();

        $evento = $this->criarEvento([
            'origem_id' => (string) $vinculo->id,
            'referencia' => $referencia,
        ]);

        Log::spy();

        foreach (range(1, 4) as $tentativa) {
            ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);
            $this->assertSame(NotaFlowsWebhookEventoStatus::Recebido, $evento->fresh()->status, 'tentativa '.$tentativa);
        }

        ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);
        $atual = $evento->fresh();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Ignorado, $atual->status);
        $this->assertSame('nota_desconhecida', $atual->erro_codigo);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => $m === 'notaflows.webhook.nota_desconhecida');
    }

    public function test_vinculo_sem_venue_ignora(): void
    {
        $evento = $this->criarEvento([
            'origem_tipo' => 'vinculo',
            'origem_id' => (string) Str::uuid(),
        ]);

        ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);

        $atual = $evento->fresh();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Ignorado, $atual->status);
        $this->assertSame('venue_inexistente', $atual->erro_codigo);
    }

    public function test_evento_de_outra_origem_ignorado(): void
    {
        $transferencia = NotaFlowsTransferencia::factory()->solicitada()->create();
        $evento = $this->criarEvento([
            'origem_tipo' => 'transferencia',
            'origem_id' => (string) $transferencia->id,
            'evento' => 'nota.autorizada',
        ]);

        ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);

        $atual = $evento->fresh();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Ignorado, $atual->status);
        $this->assertSame('evento_de_outra_origem', $atual->erro_codigo);
    }

    public function test_erro_transitorio_relanca_e_mantem_recebido(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
        ));

        $evento = $this->criarEvento([
            'origem_id' => (string) $vinculo->id,
            'referencia' => $referencia,
        ]);

        $job = new ProcessarWebhookNotaFlowsJob((string) $evento->id);

        try {
            $job->handle(
                app(SincronizarFiscalNoteAction::class),
                app(RegistrarAlertaCertificadoAction::class),
                app(AcompanharTransferenciaNotaFlowsAction::class),
            );
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $this->assertSame(NotaFlowsWebhookEventoStatus::Recebido, $evento->fresh()->status);
    }

    public function test_erro_nao_transitorio_marca_falhou(): void
    {
        $venue = $this->criarVenueComFiscal();
        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $atendimento = $this->criarComandaFechadaPaga($venue);
        $referencia = (string) Str::uuid();
        $this->criarNota($venue, $atendimento, [
            'estado' => FiscalNoteEstado::Pendente,
            'referencia' => $referencia,
            'enviada_em' => now(),
        ]);

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 vinculo_sem_escopo.',
            403,
            'vinculo_sem_escopo',
        ));

        $evento = $this->criarEvento([
            'origem_id' => (string) $vinculo->id,
            'referencia' => $referencia,
        ]);

        ProcessarWebhookNotaFlowsJob::dispatchSync((string) $evento->id);

        $atual = $evento->fresh();
        $this->assertSame(NotaFlowsWebhookEventoStatus::Falhou, $atual->status);
        $this->assertSame('vinculo_sem_escopo', $atual->erro_codigo);
    }
}
