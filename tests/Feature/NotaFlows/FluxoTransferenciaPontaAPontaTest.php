<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class FluxoTransferenciaPontaAPontaTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_VALIDO = '11.222.333/0001-81';

    private const DOCUMENTO = '11222333000181';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function criarVenueComOwner(): Venue
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Ponta a Ponta',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        $owner = User::factory()->create([
            'name' => 'Dono Ponta a Ponta',
            'email' => 'owner-'.Str::lower(Str::random(10)).'@example.com',
        ]);

        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        return $venue;
    }

    private function responderConflitoDuplicado(): void
    {
        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_documento_duplicado.',
            409,
            'organizacao_documento_duplicado',
            'Documento de organização duplicado',
        ));
    }

    private function responderTransferenciaSolicitada(): string
    {
        $uuid = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, [
            'dados' => [
                'uuid' => $uuid,
                'estado' => 'solicitada',
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->toIso8601String(),
                'encerrada_em' => null,
            ],
        ]));

        return $uuid;
    }

    private function responderConsulta(string $uuid, string $estado, array $extras = []): void
    {
        $this->fake->responder('GET', '/v1/transferencias/'.$uuid, new NotaFlowsResposta(200, [
            'dados' => array_merge([
                'uuid' => $uuid,
                'estado' => $estado,
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->subHour()->toIso8601String(),
                'encerrada_em' => null,
            ], $extras),
        ]));
    }

    public function test_409_duplicado_ate_vinculo_ativo(): void
    {
        $inicio = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($inicio);

        $venue = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-FLUXO-PONTA-A-PONTA-XYZ';

        $this->responderConflitoDuplicado();
        $transferUuid = $this->responderTransferenciaSolicitada();

        try {
            $this->app->make(ProvisionarOrganizacaoNotaFlowsAction::class)->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_em_transferencia', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($transferUuid, $transferencia->transferencia_uuid);

        // Tick 1: pedido ainda em solicitada.
        Carbon::setTestNow($inicio->copy()->addMinutes(6));
        $this->responderConsulta($transferUuid, 'solicitada');

        $exit = Artisan::call('notaflows:transferencias:acompanhar');
        $this->assertSame(0, $exit);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->fresh()->estado);
        $this->assertNotNull($transferencia->fresh()->ultima_consulta_em);

        // Tick 2: concluida dispara a retomada do vínculo e emite credencial própria.
        Carbon::setTestNow($inicio->copy()->addMinutes(13));
        $this->responderConsulta($transferUuid, 'concluida', [
            'encerrada_em' => Carbon::now()->toIso8601String(),
        ]);
        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [[
                'uuid' => $organizacaoUuid,
                'nome' => 'Bar Ponta a Ponta',
                'documento' => self::DOCUMENTO,
                'estado' => 'ativa',
            ]],
            'proximo_apos_id' => null,
        ]));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));

        $exit = Artisan::call('notaflows:transferencias:acompanhar');
        $this->assertSame(0, $exit);

        $transferencia->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Concluida, $transferencia->estado);
        $this->assertNotNull($transferencia->retomada_em);
        $this->assertNull($transferencia->venue_aberta_id);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame($clientId, $vinculo->credencial_client_id);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertCount(7, $this->fake->requisicoes());
    }

    public function test_evento_concluida_acelera_e_retoma(): void
    {
        $venue = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredoWebhook = 'SEGREDO-WEBHOOK-VINCULO-XYZ';

        $transferencia = NotaFlowsTransferencia::factory()->concluida()->create([
            'venue_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'transferencia_uuid' => (string) Str::uuid(),
            'retomada_em' => null,
            'proxima_consulta_em' => now()->addHour(),
        ]);
        $transferencia->forceFill([
            'webhook_habilitado' => true,
            'webhook_segredo' => 'SEGREDO-TRANSF-EVENTO',
        ])->save();

        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [[
                'uuid' => $organizacaoUuid,
                'nome' => 'Bar Ponta a Ponta',
                'documento' => self::DOCUMENTO,
                'estado' => 'ativa',
            ]],
            'proximo_apos_id' => null,
        ]));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => 'SEGREDO-CRED-EVENTO'],
        ]));
        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => (string) Str::uuid(), 'estado' => 'ativo'],
            'segredo_assinatura' => $segredoWebhook,
        ]));

        $corpo = json_encode(['evento' => 'transferencia.concluida'], JSON_THROW_ON_ERROR);
        $agora = time();
        $assinatura = sprintf('t=%d,v1=%s', $agora, hash_hmac('sha256', $agora.'.'.$corpo, 'SEGREDO-TRANSF-EVENTO'));

        $this->call('POST', route('api.notaflows.webhooks.transferencia', ['transferencia' => (string) $transferencia->id]), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_NOTAFLOWS_ASSINATURA' => $assinatura,
        ], $corpo)->assertStatus(202);

        $transferencia->refresh();
        $this->assertNotNull($transferencia->retomada_em);
        $this->assertNull($transferencia->webhook_segredo);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame('ativo', $vinculo->webhook_estado->value);
        $this->assertSame($segredoWebhook, $vinculo->webhook_segredo);

        // Assinatura com o segredo do vínculo não é aceita na rota de transferência.
        $semAssinatura = sprintf('t=%d,v1=%s', $agora, hash_hmac('sha256', $agora.'.'.$corpo, $segredoWebhook));

        $this->call('POST', route('api.notaflows.webhooks.transferencia', ['transferencia' => (string) $transferencia->id]), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_NOTAFLOWS_ASSINATURA' => $semAssinatura,
        ], $corpo)->assertStatus(401);
    }

    public function test_recusada_nao_cria_vinculo_e_novo_provisionar_cria_nova_tentativa(): void
    {
        $inicio = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($inicio);

        $venue = $this->criarVenueComOwner();

        $this->responderConflitoDuplicado();
        $transferUuid = $this->responderTransferenciaSolicitada();

        try {
            $this->app->make(ProvisionarOrganizacaoNotaFlowsAction::class)->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_em_transferencia', $e->codigo());
        }

        $primeira = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(1, $primeira->tentativa);

        Carbon::setTestNow($inicio->copy()->addMinutes(6));
        $this->responderConsulta($transferUuid, 'recusada', [
            'motivo_recusa' => 'contrato_em_vigor',
            'encerrada_em' => Carbon::now()->toIso8601String(),
        ]);

        $exit = Artisan::call('notaflows:transferencias:acompanhar');
        $this->assertSame(0, $exit);

        $primeira->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Recusada, $primeira->estado);
        $this->assertNull($primeira->venue_aberta_id);
        $this->assertNull($primeira->retomada_em);
        $this->assertSame(1, NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->count());

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $vinculo->estado);
        $this->assertNull($vinculo->credencial_secret);

        // Sem re-disparo automático: novo pedido só por ação manual (Provisionar).
        $this->assertCount(3, $this->fake->requisicoes());

        $this->responderConflitoDuplicado();
        $segundoUuid = $this->responderTransferenciaSolicitada();

        try {
            $this->app->make(ProvisionarOrganizacaoNotaFlowsAction::class)->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_em_transferencia', $e->codigo());
        }

        $segunda = NotaFlowsTransferencia::query()
            ->where('venue_id', $venue->id)
            ->whereNotNull('venue_aberta_id')
            ->firstOrFail();

        $this->assertNotSame($primeira->id, $segunda->id);
        $this->assertSame(2, $segunda->tentativa);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':2', $segunda->chave_idempotencia);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $segunda->estado);
        $this->assertSame($segundoUuid, $segunda->transferencia_uuid);
        $this->assertSame(2, NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->count());

        $requisicoes = $this->fake->requisicoes();
        $ultimaTransferencia = collect($requisicoes)->last(
            static fn (array $r): bool => $r['caminho'] === '/v1/transferencias' && $r['metodo'] === 'POST',
        );
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':2', $ultimaTransferencia['chaveIdempotencia']);
    }
}
