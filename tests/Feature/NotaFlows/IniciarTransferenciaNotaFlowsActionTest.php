<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\IniciarTransferenciaNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Log\Logger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class IniciarTransferenciaNotaFlowsActionTest extends TestCase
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
        Sleep::fake(false, false);
        parent::tearDown();
    }

    private function action(): IniciarTransferenciaNotaFlowsAction
    {
        return $this->app->make(IniciarTransferenciaNotaFlowsAction::class);
    }

    private function criarVenue(?string $ownerEmail = null): Venue
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Transfer',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        if ($ownerEmail !== null) {
            $owner = User::factory()->create(['name' => 'Titular', 'email' => $ownerEmail]);
            $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);
        }

        return $venue;
    }

    /**
     * @param  array<string, mixed>  $extras
     */
    private function responderTransferencia(string $estado = 'solicitada', ?string $uuid = null, int $status = 202, array $extras = []): string
    {
        $uuid ??= (string) Str::uuid();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta($status, [
            'dados' => array_merge([
                'uuid' => $uuid,
                'estado' => $estado,
                'documento' => self::DOCUMENTO,
                'escopos' => config('notaflows.escopos_vinculo'),
                'webhook_url' => null,
                'motivo_recusa' => null,
                'expira_em' => now()->addHours(72)->toIso8601String(),
                'criada_em' => now()->toIso8601String(),
                'encerrada_em' => null,
            ], $extras),
        ]));

        return $uuid;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function responderListagem(array $itens): void
    {
        $this->fake->responder('GET', '/v1/transferencias', new NotaFlowsResposta(200, [
            'dados' => $itens,
            'proximo_apos_id' => null,
        ]));
    }

    public function test_fluxo_feliz_cria_pedido_solicitada_e_audita(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $outroVenue = $this->criarVenue();
        NotaFlowsTransferencia::factory()->solicitada()->create(['venue_id' => $outroVenue->id]);

        $venue = $this->criarVenue();
        $uuid = $this->responderTransferencia('solicitada');

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame(self::DOCUMENTO, $transferencia->documento);
        $this->assertSame(1, $transferencia->tentativa);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1', $transferencia->chave_idempotencia);
        $this->assertSame($uuid, $transferencia->transferencia_uuid);
        $this->assertSame(config('notaflows.escopos_vinculo'), $transferencia->escopos);
        $this->assertSame(0, $transferencia->falhas_consecutivas);
        $this->assertNull($transferencia->ultimo_erro_codigo);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(300)));

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/transferencias', $requisicoes[0]['caminho']);
        $this->assertSame([
            'documento' => self::DOCUMENTO,
            'escopos' => config('notaflows.escopos_vinculo'),
            'webhook_url' => 'https://neurabar.test/api/notaflows/webhooks/transferencias/'.$transferencia->id,
        ], $requisicoes[0]['corpo']);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1', $requisicoes[0]['chaveIdempotencia']);

        $auditoria = AuditLog::query()->where('action', 'notaflows.transferencia.solicitada')->first();
        $this->assertNotNull($auditoria);
        $this->assertSame(['estado' => 'solicitada', 'tentativa' => 1], $auditoria->after);
    }

    public function test_varejo_aguarda_conversao_manual(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_em_varejo: Organização sem representante.',
            409,
            'organizacao_em_varejo',
            'Organização sem representante.',
        ));

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::AguardandoConversaoManual, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertNull($transferencia->transferencia_uuid);
        $this->assertSame('organizacao_em_varejo', $transferencia->ultimo_erro_codigo);
        $this->assertSame(0, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(21600)));
    }

    public function test_limite_mensal_aguarda_cota(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsLimiteException(
            'NotaFlows 429 limite_de_solicitacoes_atingido: Limite mensal atingido.',
            429,
            'limite_de_solicitacoes_atingido',
            'Limite mensal atingido.',
            null,
            [],
            86400,
        ));

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::AguardandoCota, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('limite_de_solicitacoes_atingido', $transferencia->ultimo_erro_codigo);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(86400)));
    }

    public function test_limite_mensal_sem_retry_after_usa_minimo(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsLimiteException(
            'NotaFlows 429 limite_de_solicitacoes_atingido: Limite mensal atingido.',
            429,
            'limite_de_solicitacoes_atingido',
            'Limite mensal atingido.',
        ));

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::AguardandoCota, $transferencia->estado);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(3600)));
    }

    public function test_repost_aguardando_conversao_usa_a_mesma_chave(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $chave = 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1';

        $existente = NotaFlowsTransferencia::factory()->aguardandoConversaoManual()->create([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => $chave,
            'escopos' => config('notaflows.escopos_vinculo'),
            'proxima_consulta_em' => $agora->copy()->subMinute(),
        ]);

        $uuid = $this->responderTransferencia('solicitada');

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame($existente->id, $transferencia->id);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($uuid, $transferencia->transferencia_uuid);
        $this->assertSame(1, NotaFlowsTransferencia::query()->count());

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame($chave, $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame(['documento' => self::DOCUMENTO, 'escopos' => config('notaflows.escopos_vinculo')], $requisicoes[0]['corpo']);
    }

    public function test_aguardando_com_proxima_futura_nao_chama_provedor(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $existente = NotaFlowsTransferencia::factory()->aguardandoConversaoManual()->create([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'escopos' => config('notaflows.escopos_vinculo'),
            'proxima_consulta_em' => $agora->copy()->addHour(),
        ]);

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame($existente->id, $transferencia->id);
        $this->assertSame(NotaFlowsTransferenciaEstado::AguardandoConversaoManual, $transferencia->estado);
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_ja_solicitada_adota_pedido_remoto(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $remotoUuid = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 transferencia_ja_solicitada.',
            409,
            'transferencia_ja_solicitada',
            'Transferência já solicitada.',
        ));

        $this->responderListagem([[
            'uuid' => (string) Str::uuid(),
            'estado' => 'solicitada',
            'documento' => '99888777000166',
            'motivo_recusa' => null,
            'expira_em' => $agora->copy()->addHours(72)->toIso8601String(),
            'criada_em' => $agora->toIso8601String(),
            'encerrada_em' => null,
        ]]);
        $this->responderListagem([[
            'uuid' => $remotoUuid,
            'estado' => 'consentida',
            'documento' => self::DOCUMENTO,
            'motivo_recusa' => null,
            'expira_em' => $agora->copy()->addHours(72)->toIso8601String(),
            'criada_em' => $agora->toIso8601String(),
            'encerrada_em' => null,
        ]]);

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::Consentida, $transferencia->estado);
        $this->assertSame($remotoUuid, $transferencia->transferencia_uuid);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(1800)));

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(3, $requisicoes);
        $this->assertSame(['estado' => 'solicitada'], $requisicoes[1]['consulta']);
        $this->assertSame(['estado' => 'consentida'], $requisicoes[2]['consulta']);
    }

    public function test_ja_solicitada_sem_correspondencia_falha_fechado(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 transferencia_ja_solicitada.',
            409,
            'transferencia_ja_solicitada',
            'Transferência já solicitada.',
        ));

        $this->responderListagem([]);
        $this->responderListagem([]);
        $this->responderListagem([]);

        try {
            $this->action()->execute($venue, self::DOCUMENTO);
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertSame(409, $e->status());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Pendente, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('resposta_invalida', $transferencia->ultimo_erro_codigo);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(60)));
    }

    public function test_ja_vinculada_adota_e_retoma(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-JA-VINCULADA-XYZ';

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_ja_vinculada.',
            409,
            'organizacao_ja_vinculada',
            'Organização já vinculada.',
        ));

        $orgs = ['dados' => [[
            'uuid' => $organizacaoUuid,
            'nome' => 'Bar Transfer',
            'documento' => self::DOCUMENTO,
            'estado' => 'ativa',
        ]], 'proximo_apos_id' => null];

        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, $orgs));
        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, $orgs));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::Concluida, $transferencia->estado);
        $this->assertNotNull($transferencia->retomada_em);
        $this->assertNull($transferencia->venue_aberta_id);

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame($segredo, $vinculo->credencial_secret);
    }

    public function test_ja_vinculada_nao_resolvida_bloqueia(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_ja_vinculada.',
            409,
            'organizacao_ja_vinculada',
            'Organização já vinculada.',
        ));

        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => [],
            'proximo_apos_id' => null,
        ]));

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::Bloqueada, $transferencia->estado);
        $this->assertNull($transferencia->venue_aberta_id);
        $this->assertNull($transferencia->proxima_consulta_em);
        $this->assertSame('organizacao_ja_vinculada_nao_resolvida', $transferencia->ultimo_erro_codigo);
    }

    public function test_erros_de_negocio_bloqueiam(): void
    {
        $excecoes = [
            'organizacao_nao_encontrada' => new NotaFlowsNaoEncontradoException(
                'NotaFlows 404 organizacao_nao_encontrada.',
                404,
                'organizacao_nao_encontrada',
                'Organização não encontrada.',
            ),
            'organizacao_inativa' => new NotaFlowsConflitoException(
                'NotaFlows 409 organizacao_inativa.',
                409,
                'organizacao_inativa',
                'Organização inativa.',
            ),
            'escopo_nao_permitido' => new NotaFlowsValidacaoException(
                'NotaFlows 422 escopo_nao_permitido.',
                422,
                'escopo_nao_permitido',
                'Escopo não permitido.',
            ),
        ];

        foreach ($excecoes as $codigo => $excecao) {
            $venue = $this->criarVenue();
            $this->fake->responder('POST', '/v1/transferencias', $excecao);

            $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

            $this->assertSame(NotaFlowsTransferenciaEstado::Bloqueada, $transferencia->estado, $codigo);
            $this->assertNull($transferencia->venue_aberta_id, $codigo);
            $this->assertSame($codigo, $transferencia->ultimo_erro_codigo, $codigo);

            // Controle: um novo pedido manual após bloqueada usa nova tentativa.
            $this->assertSame($venue->id, $transferencia->venue_id);
        }
    }

    public function test_revendedor_suspenso_mantem_pendente(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 revendedor_suspenso.',
            403,
            'revendedor_suspenso',
            'Revendedor suspenso.',
        ));

        try {
            $this->action()->execute($venue, self::DOCUMENTO);
            $this->fail('Esperava NotaFlowsAcessoNegadoException.');
        } catch (NotaFlowsAcessoNegadoException $e) {
            $this->assertSame('revendedor_suspenso', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Pendente, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('revendedor_suspenso', $transferencia->ultimo_erro_codigo);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(60)));
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1', $transferencia->chave_idempotencia);
    }

    public function test_erro_transitorio_mantem_pendente_com_backoff(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($venue, self::DOCUMENTO);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Pendente, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('servico_indisponivel', $transferencia->ultimo_erro_codigo);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(60)));

        Carbon::setTestNow($agora->copy()->addSeconds(61));
        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($venue, self::DOCUMENTO);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $transferencia->refresh();
        $this->assertSame(2, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo(Carbon::now()->addSeconds(120)));
        $this->assertSame(2, count($this->fake->requisicoes()));
    }

    public function test_chave_reutilizada_troca_chave_uma_vez(): void
    {
        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 chave_idempotencia_reutilizada.',
            409,
            'chave_idempotencia_reutilizada',
            'Chave reutilizada.',
        ));
        $uuid = $this->responderTransferencia('solicitada');

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($uuid, $transferencia->transferencia_uuid);
        $this->assertSame(2, $transferencia->tentativa);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':2', $transferencia->chave_idempotencia);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':2', $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
    }

    public function test_chave_reutilizada_segunda_ocorrencia_propaga(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        for ($i = 0; $i < 2; $i++) {
            $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
                'NotaFlows 409 chave_idempotencia_reutilizada.',
                409,
                'chave_idempotencia_reutilizada',
                'Chave reutilizada.',
            ));
        }

        try {
            $this->action()->execute($venue, self::DOCUMENTO);
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame('chave_idempotencia_reutilizada', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Pendente, $transferencia->estado);
        $this->assertSame(2, $transferencia->tentativa);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':2', $transferencia->chave_idempotencia);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertSame(2, count($this->fake->requisicoes()));
    }

    public function test_lock_ocupado_falha_com_codigo(): void
    {
        $venue = $this->criarVenue();

        Sleep::fake(true, true);
        $lock = Cache::lock('notaflows:transferencia:'.$venue->id, 60);
        $this->assertTrue($lock->get());

        try {
            try {
                $this->action()->execute($venue, self::DOCUMENTO);
                $this->fail('Esperava NotaFlowsProvisionamentoException.');
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('provisionamento_em_andamento', $e->codigo());
            }

            $this->assertSame([], $this->fake->requisicoes());
            $this->assertSame(0, NotaFlowsTransferencia::query()->count());
        } finally {
            $lock->release();
        }
    }

    public function test_novo_pedido_apos_recusa_usa_nova_tentativa_e_chave(): void
    {
        $venue = $this->criarVenue();

        $anterior = NotaFlowsTransferencia::factory()->recusada()->create([
            'venue_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
        ]);

        $uuid = $this->responderTransferencia('solicitada');

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertNotSame($anterior->id, $transferencia->id);
        $this->assertSame(2, $transferencia->tentativa);
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':2', $transferencia->chave_idempotencia);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame($uuid, $transferencia->transferencia_uuid);
        $this->assertNull($anterior->fresh()->venue_aberta_id);
        $this->assertSame(2, NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->count());
        $this->assertSame(1, count($this->fake->requisicoes()));
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':2', $this->fake->requisicoes()[0]['chaveIdempotencia']);
    }

    public function test_auditoria_e_log_sem_dado_sensivel(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $email = 'dono.segredo@example.com';
        $venue = $this->criarVenue($email);

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsConflitoException(
            'NotaFlows 409 organizacao_em_varejo.',
            409,
            'organizacao_em_varejo',
            'Organização sem representante.',
        ));

        $this->action()->execute($venue, self::DOCUMENTO);

        Carbon::setTestNow($agora->copy()->addSeconds(21601));
        $this->responderTransferencia('solicitada');
        $this->action()->execute($venue, self::DOCUMENTO);

        $registros = $handler->getRecords();
        $serializadoLog = (string) json_encode(array_map(static fn ($r) => [$r->message, $r->context], $registros));

        $this->assertStringNotContainsString(self::DOCUMENTO, $serializadoLog);
        $this->assertStringNotContainsString($email, $serializadoLog);

        $erros = array_values(array_filter($registros, static fn ($r): bool => $r->message === 'notaflows.transferencia.erro'));
        $this->assertNotEmpty($erros);
        $this->assertEqualsCanonicalizing(['venue_id', 'etapa', 'codigo', 'principal'], array_keys($erros[0]->context));

        $auditorias = AuditLog::query()->get();
        $this->assertNotEmpty($auditorias);
        $serializadoAuditoria = (string) json_encode($auditorias->toArray());
        $this->assertStringNotContainsString(self::DOCUMENTO, $serializadoAuditoria);
        $this->assertStringNotContainsString($email, $serializadoAuditoria);

        foreach ($auditorias as $auditoria) {
            $this->assertEqualsCanonicalizing(['estado', 'tentativa'], array_keys($auditoria->after));
        }
    }

    public function test_unique_aberta_impede_segundo_pedido_em_corrida(): void
    {
        $venue = $this->criarVenue();
        $competidorId = (string) Str::uuid();
        $disparado = false;

        DB::connection('saas')->listen(function ($query) use (&$disparado, $competidorId, $venue): void {
            if ($disparado) {
                return;
            }

            $sql = (string) $query->sql;

            if (! str_contains($sql, 'notaflows_transferencias') || ! str_contains($sql, 'venue_aberta_id')) {
                return;
            }

            $disparado = true;

            DB::connection('saas')->table('notaflows_transferencias')->insert([
                'id' => $competidorId,
                'venue_id' => $venue->id,
                'venue_aberta_id' => $venue->id,
                'documento' => self::DOCUMENTO,
                'tentativa' => 1,
                'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
                'transferencia_uuid' => (string) Str::uuid(),
                'estado' => 'solicitada',
                'escopos' => json_encode(config('notaflows.escopos_vinculo')),
                'falhas_consecutivas' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertTrue($disparado);
        $this->assertSame($competidorId, $transferencia->id);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $transferencia->estado);
        $this->assertSame(1, NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->count());
        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_sem_base_url_nao_envia_webhook_url(): void
    {
        config(['notaflows.webhook.base_url' => null]);

        $venue = $this->criarVenue();
        $this->responderTransferencia('solicitada');

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertFalse($transferencia->webhook_habilitado);
        $requisicao = $this->fake->requisicoes()[0];
        $this->assertArrayNotHasKey('webhook_url', $requisicao['corpo']);
        $this->assertSame(['documento', 'escopos'], array_keys($requisicao['corpo']));
    }

    public function test_pedido_legado_nao_muda_corpo_do_repost(): void
    {
        config(['notaflows.webhook.base_url' => 'https://neurabar.test']);

        $venue = $this->criarVenue();
        $legado = NotaFlowsTransferencia::factory()->create([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
            'estado' => NotaFlowsTransferenciaEstado::Pendente,
            'proxima_consulta_em' => null,
            'webhook_habilitado' => false,
        ]);

        $this->responderTransferencia('solicitada');

        $resultado = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame($legado->id, $resultado->id);
        $this->assertFalse($resultado->webhook_habilitado);

        $requisicao = $this->fake->requisicoes()[0];
        $this->assertArrayNotHasKey('webhook_url', $requisicao['corpo']);
        $this->assertSame(['documento', 'escopos'], array_keys($requisicao['corpo']));
        $this->assertSame('neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1', $requisicao['chaveIdempotencia']);
    }

    public function test_segredo_do_202_e_gravado_criptografado(): void
    {
        $segredo = 'SEGREDO-ASSINATURA-202-XYZ';

        $venue = $this->criarVenue();
        $this->responderTransferencia('solicitada', null, 202, ['segredo_assinatura' => $segredo]);

        $transferencia = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame($segredo, $transferencia->fresh()->webhook_segredo);
        $this->assertArrayNotHasKey('webhook_segredo', $transferencia->fresh()->toArray());

        $cru = DB::connection('saas')->table('notaflows_transferencias')->where('id', $transferencia->id)->value('webhook_segredo');
        $this->assertIsString($cru);
        $this->assertNotSame($segredo, $cru);
        $this->assertStringNotContainsString($segredo, $cru);
        $this->assertSame($segredo, Crypt::decryptString($cru));
    }

    public function test_replay_sem_segredo_nao_falha_e_nao_apaga(): void
    {
        $venue = $this->criarVenue();
        $existente = NotaFlowsTransferencia::factory()->create([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
            'estado' => NotaFlowsTransferenciaEstado::Pendente,
            'proxima_consulta_em' => null,
            'webhook_habilitado' => true,
        ]);
        $existente->forceFill(['webhook_segredo' => 'SEGREDO-EXISTENTE-XYZ'])->save();

        $this->responderTransferencia('solicitada', null, 200, []);

        $resultado = $this->action()->execute($venue, self::DOCUMENTO);

        $this->assertSame('SEGREDO-EXISTENTE-XYZ', $resultado->fresh()->webhook_segredo);
        $this->assertSame(NotaFlowsTransferenciaEstado::Solicitada, $resultado->fresh()->estado);
    }

    public function test_503_webhooks_chave_ausente_usa_backoff(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();

        $this->fake->responder('POST', '/v1/transferencias', new NotaFlowsServidorException(
            'NotaFlows 503 webhooks_chave_ausente.',
            503,
            'webhooks_chave_ausente',
        ));

        try {
            $this->action()->execute($venue, self::DOCUMENTO);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame('webhooks_chave_ausente', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame('webhooks_chave_ausente', $transferencia->ultimo_erro_codigo);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(60)));
        $this->assertArrayHasKey('webhook_url', $this->fake->requisicoes()[0]['corpo']);
    }

    public function test_estado_desconhecido_no_post_falha_fechado(): void
    {
        $agora = Carbon::parse('2026-12-28 12:00:00');
        Carbon::setTestNow($agora);

        $venue = $this->criarVenue();
        $this->responderTransferencia('xpto');

        try {
            $this->action()->execute($venue, self::DOCUMENTO);
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
        }

        $transferencia = NotaFlowsTransferencia::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsTransferenciaEstado::Pendente, $transferencia->estado);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame('resposta_invalida', $transferencia->ultimo_erro_codigo);
        $this->assertSame(1, $transferencia->falhas_consecutivas);
        $this->assertTrue($transferencia->proxima_consulta_em->equalTo($agora->copy()->addSeconds(60)));
    }
}
