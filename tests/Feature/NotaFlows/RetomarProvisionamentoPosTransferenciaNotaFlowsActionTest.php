<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\RetomarProvisionamentoPosTransferenciaNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsTransferenciaEstado;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\NotaFlowsTransferencia;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class RetomarProvisionamentoPosTransferenciaNotaFlowsActionTest extends TestCase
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

    private function action(): RetomarProvisionamentoPosTransferenciaNotaFlowsAction
    {
        return $this->app->make(RetomarProvisionamentoPosTransferenciaNotaFlowsAction::class);
    }

    private function criarVenue(?string $email = null): Venue
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Retomar',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        if ($email !== null) {
            $owner = User::factory()->create(['name' => 'Titular Retomar', 'email' => $email]);
            $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);
        }

        return $venue;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarTransferenciaConcluida(Venue $venue, array $overrides = []): NotaFlowsTransferencia
    {
        return NotaFlowsTransferencia::factory()->concluida()->create(array_merge([
            'venue_id' => $venue->id,
            'venue_aberta_id' => $venue->id,
            'documento' => self::DOCUMENTO,
            'tentativa' => 1,
            'chave_idempotencia' => 'neurabar:transf:'.$venue->id.':'.self::DOCUMENTO.':1',
            'transferencia_uuid' => (string) Str::uuid(),
            'escopos' => config('notaflows.escopos_vinculo'),
            'retomada_em' => null,
        ], $overrides));
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function responderOrganizacoes(array $itens): void
    {
        $this->fake->responder('GET', '/v1/revendedor/organizacoes', new NotaFlowsResposta(200, [
            'dados' => $itens,
            'proximo_apos_id' => null,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function organizacao(string $uuid, string $estado = 'ativa', string $documento = self::DOCUMENTO): array
    {
        return [
            'uuid' => $uuid,
            'nome' => 'Bar Retomar',
            'documento' => $documento,
            'estado' => $estado,
        ];
    }

    private function responderCredencial(string $organizacaoUuid, string $clientId, string $segredo): void
    {
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));
    }

    public function test_retoma_e_emite_credencial_propria(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-RETOMADA-XYZ';

        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([
            $this->organizacao((string) Str::uuid(), 'ativa', '99888777000166'),
            $this->organizacao($organizacaoUuid, 'suspensa'),
            $this->organizacao($organizacaoUuid, 'ativa'),
        ]);
        $this->responderCredencial($organizacaoUuid, $clientId, $segredo);

        $vinculo = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame($clientId, $vinculo->credencial_client_id);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertSame('ativa', $vinculo->estado_remoto);
        $this->assertSame(config('notaflows.escopos_vinculo'), $vinculo->escopos);

        $transferencia->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Concluida, $transferencia->estado);
        $this->assertNotNull($transferencia->retomada_em);
        $this->assertNull($transferencia->venue_aberta_id);
        $this->assertNull($transferencia->ultimo_erro_codigo);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(3, $requisicoes);
        $this->assertSame('GET', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/revendedor/organizacoes', $requisicoes[0]['caminho']);
        $this->assertSame('POST', $requisicoes[1]['metodo']);
        $this->assertSame("/v1/organizacoes/{$organizacaoUuid}/credenciais", $requisicoes[1]['caminho']);
        $this->assertSame(config('notaflows.escopos_credencial_delegada'), $requisicoes[1]['corpo']['escopos']);
        $this->assertSame('neurabar:cred:'.$venue->id.':1', $requisicoes[1]['chaveIdempotencia']);

        $this->assertTrue(
            AuditLog::query()->where('action', 'notaflows.transferencia.retomada')->exists(),
        );
    }

    public function test_sem_correspondencia_nao_vincula(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([
            $this->organizacao((string) Str::uuid(), 'ativa', '99888777000166'),
            $this->organizacao((string) Str::uuid(), 'suspensa'),
        ]);

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_nao_resolvida', $e->codigo());
        }

        $transferencia->refresh();
        $this->assertSame(NotaFlowsTransferenciaEstado::Concluida, $transferencia->estado);
        $this->assertNull($transferencia->retomada_em);
        $this->assertSame($venue->id, $transferencia->venue_aberta_id);
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_ambiguidade_nao_vincula(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([
            $this->organizacao((string) Str::uuid()),
            $this->organizacao((string) Str::uuid()),
        ]);

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_nao_resolvida', $e->codigo());
        }

        $this->assertNull($transferencia->fresh()->retomada_em);
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
    }

    public function test_organizacao_inativa_nao_vincula(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([
            $this->organizacao((string) Str::uuid(), 'suspensa'),
        ]);

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_nao_resolvida', $e->codigo());
        }

        $this->assertNull($transferencia->fresh()->retomada_em);
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
    }

    public function test_uuid_de_outro_venue_nao_vincula(): void
    {
        $outroVenue = $this->criarVenue();
        $organizacaoUuid = (string) Str::uuid();
        NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $outroVenue->id,
            'organizacao_uuid' => $organizacaoUuid,
        ]);

        $venue = $this->criarVenue('titular@example.com');
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([$this->organizacao($organizacaoUuid)]);

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_nao_resolvida', $e->codigo());
        }

        $this->assertNull($transferencia->fresh()->retomada_em);
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
        $this->assertSame($organizacaoUuid, NotaFlowsOrganizacao::query()->where('venue_id', $outroVenue->id)->value('organizacao_uuid'));
    }

    public function test_pedido_nao_concluido_e_rejeitado(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $transferencia = NotaFlowsTransferencia::factory()->solicitada()->create([
            'venue_id' => $venue->id,
            'documento' => self::DOCUMENTO,
        ]);

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(0, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
    }

    public function test_reentrada_e_idempotente(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $organizacaoUuid = (string) Str::uuid();
        $segredo = 'SEGREDO-REENTRADA-XYZ';

        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
            'credencial_secret' => $segredo,
        ]);
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([$this->organizacao($organizacaoUuid)]);

        $retornado = $this->action()->execute($transferencia);

        $this->assertSame($vinculo->id, $retornado->id);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $retornado->estado);
        $this->assertSame($organizacaoUuid, $retornado->organizacao_uuid);
        $this->assertSame($segredo, $retornado->fresh()->credencial_secret);
        $this->assertCount(1, $this->fake->requisicoes());
        $this->assertSame('GET', $this->fake->requisicoes()[0]['metodo']);

        $transferencia->refresh();
        $this->assertNotNull($transferencia->retomada_em);
        $this->assertNull($transferencia->venue_aberta_id);
    }

    public function test_vinculo_ativo_com_outro_uuid_nao_e_sobrescrito(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $uuidExistente = (string) Str::uuid();
        $uuidTransferido = (string) Str::uuid();

        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $uuidExistente,
        ]);
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([$this->organizacao($uuidTransferido)]);

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
        }

        $this->assertSame($uuidExistente, $vinculo->fresh()->organizacao_uuid);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->fresh()->estado);
        $this->assertNull($transferencia->fresh()->retomada_em);
        $this->assertSame($venue->id, $transferencia->fresh()->venue_aberta_id);
    }

    public function test_credencial_nome_duplicado_recupera_por_rotacao(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-RETOMADA-ROTACAO-XYZ';
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([$this->organizacao($organizacaoUuid)]);
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsConflitoException(
            'NotaFlows 409 credencial_nome_duplicado: Credencial já existe.',
            409,
            'credencial_nome_duplicado',
            'Credencial já existe.',
        ));
        $this->fake->responder('GET', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsResposta(200, [
            'dados' => [[
                'client_id' => $clientId,
                'nome' => 'neurabar-integracao',
                'revogada_em' => null,
            ]],
        ]));
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais/{$clientId}/rotacao", new NotaFlowsResposta(200, [
            'client_secret' => $segredo,
            'segredo_disponivel' => true,
        ]));

        $vinculo = $this->action()->execute($transferencia);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame($clientId, $vinculo->credencial_client_id);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertNotNull($transferencia->fresh()->retomada_em);
        $this->assertCount(5, $this->fake->requisicoes());
    }

    public function test_falha_na_credencial_permite_retentar(): void
    {
        $venue = $this->criarVenue('titular@example.com');
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-RETOMADA-RETENTAR-XYZ';
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([$this->organizacao($organizacaoUuid)]);
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel.',
            503,
            'servico_indisponivel',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($transferencia);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $vinculo = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertNull($vinculo->credencial_secret);
        $this->assertNull($transferencia->fresh()->retomada_em);
        $this->assertSame($venue->id, $transferencia->fresh()->venue_aberta_id);

        $this->responderOrganizacoes([$this->organizacao($organizacaoUuid)]);
        $this->responderCredencial($organizacaoUuid, $clientId, $segredo);

        $vinculo = $this->action()->execute($transferencia->fresh());

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertNotNull($transferencia->fresh()->retomada_em);
        $this->assertNull($transferencia->fresh()->venue_aberta_id);
    }

    public function test_segredo_nao_aparece_em_log_nem_auditoria(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $venue = $this->criarVenue('titular.segredo@example.com');
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-VARREDURA-RETOMADA-XYZ';
        $transferencia = $this->criarTransferenciaConcluida($venue);

        $this->responderOrganizacoes([$this->organizacao($organizacaoUuid)]);
        $this->responderCredencial($organizacaoUuid, $clientId, $segredo);

        $this->action()->execute($transferencia);

        $serializadoLog = (string) json_encode(array_map(
            static fn ($r) => [$r->message, $r->context],
            $handler->getRecords(),
        ));

        $this->assertStringNotContainsString($segredo, $serializadoLog);
        $this->assertStringNotContainsString('titular.segredo@example.com', $serializadoLog);
        $this->assertStringNotContainsString(self::DOCUMENTO, $serializadoLog);

        $auditorias = AuditLog::query()->get();
        $this->assertNotEmpty($auditorias);
        $serializadoAuditoria = (string) json_encode($auditorias->toArray());
        $this->assertStringNotContainsString($segredo, $serializadoAuditoria);
        $this->assertStringNotContainsString('titular.segredo@example.com', $serializadoAuditoria);

        $retomada = AuditLog::query()->where('action', 'notaflows.transferencia.retomada')->firstOrFail();
        $this->assertEqualsCanonicalizing(['estado', 'tentativa'], array_keys($retomada->after));
    }
}
