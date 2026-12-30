<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AcompanharTransferenciaNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class AcompanharTransferenciaNotaFlowsActionTest extends TestCase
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

    private function action(): AcompanharTransferenciaNotaFlowsAction
    {
        return $this->app->make(AcompanharTransferenciaNotaFlowsAction::class);
    }

    private function criarVenue(?string $email = null): Venue
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Acompanhar',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        if ($email !== null) {
            $owner = User::factory()->create(['name' => 'Titular Acompanhar', 'email' => $email]);
            $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);
        }

        return $venue;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarTransferencia(Venue $venue, string $estado = 'solicitada', array $overrides = []): NotaFlowsTransferencia
    {
        return NotaFlowsTransferencia::factory()->create(array_merge([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
            'transferencia_uuid' => (string) Str::uuid(),
            'estado' => NotaFlowsTransferenciaEstado::from($estado),
            'escopos' => config('notaflows.escopos_vinculo'),
            'motivo_recusa' => null,
            'expira_em' => now()->addHours(72),
            'solicitada_em' => now(),
            'encerrada_em' => null,
            'retomada_em' => null,
            'proxima_consulta_em' => now()->addMinutes(5),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $extras
     */
    private function responderConsulta(string $uuid, string $estado, array $extras = []): void
    {
        $this->fake->responder('GET', '/v1/transferencias/'.$uuid, new NotaFlowsResposta(200, [
            'dados' => array_merge([
                'uuid' => $uuid,
                'estado' => $estado,
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'webhook_url' => null,
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->subHour()->toIso8601String(),
                'encerrada_em' => null,
            ], $extras),
        ]));
    }

    private function responderRetomada(string $organizacaoUuid, string $clientId, string $segredo): void
    {
        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [[
                'uuid' => $organizacaoUuid,
                'nome' => 'Bar Acompanhar',
                'documento' => self::DOCUMENTO,
                'estado' => 'ativa',
            ]],
            'proximo_apos_id' => null,
        ]));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));
    }

    public function test_fluxo_feliz_ate_concluida_retoma_vinculo(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue('titular@example.com');
        $transferencia = $this->criarTransferencia($venue, 'solicitada');
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-ACOMPANHAR-XYZ';

        $outroVenue = $this->criarVenue();
        $ruido = $this->criarTransferencia($outroVenue, 'solicitada');

        $this->responderConsulta($transferencia->transferencia_uuid, 'consentida');

        $transferencia = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Consentida, $transferencia->estado);
        $this->assertTrue($transferencia->ultima_consulta_em->equalTo($agora));
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(1800)));
        $this->assertSame(0, $transferencia->falhas_consecutivas);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $ruido->fresh()->estado);
        $this->assertTrue(AuditLog::query()->where('action', 'notaflows.transferencia.consentida')->exists());

        $this->responderConsulta($transferencia->transferencia_uuid, 'concluida', [
            'encerrada_em' => $agora->toIso8601String(),
        ]);
        $this->responderRetomada($organizacaoUuid, $clientId, $segredo);

        $transferencia = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Concluida, $transferencia->estado);
        $this->assertNotNull($transferencia->retomada_em);
        $this->assertNull($transferencia->venue_aberta_id);
        $this->assertNull($transferencia->ultimo_erro_codigo);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertTrue(AuditLog::query()->where('action', 'notaflows.transferencia.concluida')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'notaflows.transferencia.retomada')->exists());

        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $ruido->fresh()->estado);
        $this->assertCount(5, $this->fake->requisicoes());
    }

    public function test_recusada_grava_motivo_e_encerra(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->responderConsulta($transferencia->transferencia_uuid, 'recusada', [
            'motivo_recusa' => 'contrato_em_vigor',
            'encerrada_em' => $agora->toIso8601String(),
        ]);

        $transferencia = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Recusada, $transferencia->estado);
        $this->assertSame('contrato_em_vigor', $transferencia->motivo_recusa);
        $this->assertNull($transferencia->venue_aberta_id);
        $this->assertNull($transferencia->proxima_consulta_em);
        $this->assertNotNull($transferencia->encerrada_em);
        $this->assertTrue(AuditLog::query()->where('action', 'notaflows.transferencia.recusada')->exists());
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
    }

    public function test_recusa_do_titular_sem_motivo(): void
    {
        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->responderConsulta($transferencia->transferencia_uuid, 'recusada', ['motivo_recusa' => null]);

        $transferencia = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Recusada, $transferencia->estado);
        $this->assertNull($transferencia->motivo_recusa);
        $this->assertNull($transferencia->venue_aberta_id);
    }

    public function test_expirada_e_cancelada_encerram(): void
    {
        foreach (['expirada', 'cancelada'] as $estado) {
            $venue = $this->criarVenue();
            $transferencia = $this->criarTransferencia($venue, 'solicitada');

            $this->responderConsulta($transferencia->transferencia_uuid, $estado);

            $transferencia = $this->action()->execute($transferencia);

            $this->assertSame(NotaFlowsTransferenciaEstado::from($estado), $transferencia->estado);
            $this->assertNull($transferencia->venue_aberta_id, $estado);
            $this->assertNull($transferencia->proxima_consulta_em, $estado);
        }
    }

    public function test_em_arbitragem_continua_aberto(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->responderConsulta($transferencia->transferencia_uuid, 'em_arbitragem');

        $transferencia = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::EmArbitragem, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(21600)));
        $this->assertNull($transferencia->motivo_recusa);
    }

    public function test_estado_desconhecido_falha_fechado(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->responderConsulta($transferencia->transferencia_uuid, 'xpto');

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertSame(200, $e->status());
        }

        $transferencia->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('resposta_invalida', $transferencia->ultimo_erro_codigo);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(60)));
    }

    public function test_erro_transitorio_aplica_backoff_exponencial(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        foreach ([1 => 60, 2 => 120] as $falhasEsperadas => $segundos) {
            $this->fake->responder('GET', '/v1/transferencias/'.$transferencia->transferencia_uuid, new NotaFlowsServidorException(
                'NotaFlows 500 erro_interno.',
                500,
                'erro_interno',
                'Erro interno.',
            ));

            try {
                $this->action()->execute($transferencia);
                $this->fail('Esperava NotaFlowsServidorException.');
            } catch (NotaFlowsServidorException) {
                // esperado
            }

            $transferencia->refresh();
            $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
            $this->assertSame($venue->id, $transferencia->venue_aberta_id);
            $this->assertSame('erro_interno', $transferencia->ultimo_erro_codigo);
            $this->assertSame($falhasEsperadas, $transferencia->falhas_consecutivas);
            $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds($segundos)));
        }
    }

    public function test_429_respeita_retry_after(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->fake->responder('GET', '/v1/transferencias/'.$transferencia->transferencia_uuid, new NotaFlowsLimiteException(
            'NotaFlows 429 limite_requisicoes.',
            429,
            'limite_requisicoes',
            'Limite de requisições.',
            null,
            [],
            120,
        ));

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsLimiteException.');
        } catch (NotaFlowsLimiteException $e) {
            $this->assertSame('limite_requisicoes', $e->codigo());
        }

        $transferencia->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('limite_requisicoes', $transferencia->ultimo_erro_codigo);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(120)));
    }

    public function test_concluida_sem_organizacao_resolvivel_repete(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue('titular@example.com');
        $transferencia = $this->criarTransferencia($venue, 'concluida', [
            'retomada_em' => null,
            'encerrada_em' => $agora,
        ]);

        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [],
            'proximo_apos_id' => null,
        ]));

        $resultado = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Concluida, $resultado->estado);
        $this->assertNull($resultado->retomada_em);
        $this->assertSame($venue->id, $resultado->venue_aberta_id);
        $this->assertSame('organizacao_nao_resolvida', $resultado->ultimo_erro_codigo);
        $this->assertTrue($resultado->proxima_consulta_em->equalTo($agora->copy()->addSeconds(600)));
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
    }

    public function test_lock_ocupado_pula(): void
    {
        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $lock = Cache::lock('notaflows:transferencia:'.$venue->id, 60);
        $this->assertTrue($lock->get());

        try {
            $resultado = $this->action()->execute($transferencia);

            $this->assertSame($transferencia->id, $resultado->id);
            $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $resultado->fresh()->estado);
            $this->assertSame([], $this->fake->requisicoes());
        } finally {
            $lock->release();
        }
    }

    public function test_retomada_ocorre_fora_do_lock_de_transferencia(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $transferencia = $this->criarTransferencia($venue, 'concluida', [
            'retomada_em' => null,
            'encerrada_em' => now(),
        ]);
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-LOCK-RETOMADA-XYZ';

        $fakeInterno = new FakeNotaFlowsClient;
        $fakeInterno->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [[
                'uuid' => $organizacaoUuid,
                'nome' => 'Bar Acompanhar',
                'documento' => self::DOCUMENTO,
                'estado' => 'ativa',
            ]],
            'proximo_apos_id' => null,
        ]));
        $fakeInterno->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));

        $espiao = new class($fakeInterno, $venue) implements NotaFlowsContract
        {
            public ?bool $lockLivreDuranteRetomar = null;

            public function __construct(
                private readonly FakeNotaFlowsClient $interno,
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

            public function baixar(
                NotaFlowsPrincipal $principal,
                string $caminho,
                array $tiposAceitos,
                int $maxBytes,
            ): NotaFlowsArquivo {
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

        $resultado = $this->action()->execute($transferencia);

        $this->assertTrue($espiao->lockLivreDuranteRetomar, 'Retomar foi chamado com o lock de transferência ainda adquirido.');
        $this->assertNotNull($resultado->retomada_em);
        $this->assertNull($resultado->venue_aberta_id);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail()->estado);
    }

    public function test_pendente_delega_ao_iniciar(): void
    {
        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'pendente', [
            'transferencia_uuid' => null,
            'proxima_consulta_em' => null,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
        ]);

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

        $resultado = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $resultado->estado);
        $this->assertSame($uuid, $resultado->transferencia_uuid);
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame('POST', $this->fake->requisicoes()[0]['metodo']);
    }

    public function test_404_transferencia_nao_encontrada_e_resposta_invalida_nao_destrutiva(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada');

        $this->fake->responder('GET', '/v1/transferencias/'.$transferencia->transferencia_uuid, new NotaFlowsNaoEncontradoException(
            'NotaFlows 404 transferencia_nao_encontrada.',
            404,
            'transferencia_nao_encontrada',
            'Transferência não encontrada.',
        ));

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }

        $transferencia->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('resposta_invalida', $transferencia->ultimo_erro_codigo);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(60)));
    }

    public function test_concluida_ja_retomada_nao_chama_nada(): void
    {
        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'concluida', [
            'venue_aberta_id' => null,
            'retomada_em' => now(),
            'proxima_consulta_em' => null,
        ]);

        $resultado = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Concluida, $resultado->estado);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_estado_final_apaga_segredo_de_webhook(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'solicitada', [
            'webhook_habilitado' => true,
            'webhook_segredo' => 'SEGREDO-FINAL-XYZ',
        ]);
        $transferencia->forceFill(['webhook_segredo' => 'SEGREDO-FINAL-XYZ'])->save();

        $this->responderConsulta($transferencia->transferencia_uuid, 'recusada', [
            'motivo_recusa' => 'outro',
            'encerrada_em' => $agora->toIso8601String(),
        ]);

        $resultado = $this->action()->execute($transferencia);

        $this->assertNull($resultado->webhook_segredo);
        $this->assertNull($resultado->venue_aberta_id);

        $cru = DB::connection('saas')
            ->table('notaflows_transferencias')
            ->where('id', $transferencia->id)
            ->value('webhook_segredo');
        $this->assertNull($cru);
    }

    public function test_transferencia_final_nao_consulta_provedor(): void
    {
        $venue = $this->criarVenue();
        $transferencia = $this->criarTransferencia($venue, 'recusada', [
            'venue_aberta_id' => null,
            'motivo_recusa' => 'outro',
            'proxima_consulta_em' => null,
        ]);

        $resultado = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsTransferenciaEstado::Recusada, $resultado->estado);
        $this->assertSame([], $this->fake->requisicoes());
    }
}
