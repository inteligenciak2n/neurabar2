<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\ProvisionarOrganizacaoNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsVinculoEstado;
use App\Enums\UserRole;
use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Database\QueryException;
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

/**
 * Provisionamento idempotente e recuperável do vínculo (T2.4).
 *
 * Referência do plano: ProvisionarOrganizacaoNotaFlowsActionTest.
 */
class ProvisionarOrganizacaoNotaFlowsActionTest extends TestCase
{
    use RefreshAllDatabases;

    private const CNPJ_VALIDO = '11.222.333/0001-81';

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

    private function action(): ProvisionarOrganizacaoNotaFlowsAction
    {
        return $this->app->make(ProvisionarOrganizacaoNotaFlowsAction::class);
    }

    /**
     * @param  array<string, mixed>  $atributosVenue
     * @return array{0: Venue, 1: User}
     */
    private function criarVenueComOwner(array $atributosVenue = [], ?string $emailOwner = null): array
    {
        $venue = Venue::factory()->create(array_merge([
            'name' => 'Bar Teste',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ], $atributosVenue));

        $owner = User::factory()->create([
            'name' => 'Dono Inicial',
            'email' => $emailOwner ?? 'owner-'.Str::lower(Str::random(10)).'@example.com',
        ]);

        $venue->users()->attach($owner->id, ['role' => UserRole::Owner->value]);

        return [$venue, $owner];
    }

    private function responderOrganizacao(string $uuid, string $estado = 'ativa', int $status = 201, array $headers = []): void
    {
        $recurso = [
            'uuid' => $uuid,
            'nome' => 'Bar Teste',
            'documento' => '11222333000181',
            'estado' => $estado,
            'usuario_inicial' => ['nome' => 'Dono Inicial', 'email' => 'owner@example.com'],
            'vinculo' => ['estado' => 'ativo', 'escopos' => config('notaflows.escopos_vinculo')],
        ];

        // Real: 201 devolve o recurso na raiz; replay 200 envelopa em `dados`.
        $corpo = $status === 201 ? $recurso : ['dados' => $recurso];

        $this->fake->responder(
            'POST',
            '/v1/organizacoes',
            new NotaFlowsResposta($status, $corpo, $headers),
        );
    }

    private function responderCredencial(string $organizacaoUuid, string $clientId, string $segredo, bool $naRaiz = false): void
    {
        $dados = ['client_id' => $clientId, 'client_secret' => $segredo];

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsResposta(200, $naRaiz ? array_merge($dados, ['segredo_disponivel' => true]) : ['dados' => $dados]),
        );
    }

    public function test_fluxo_feliz_chega_a_ativo(): void
    {
        [$venue, $owner] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-FLUJO-FELIZ-XYZ';

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, $segredo);

        $vinculo = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
        $this->assertSame('ativa', $vinculo->estado_remoto);
        $this->assertSame($clientId, $vinculo->credencial_client_id);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertSame(1, $vinculo->tentativa_credencial);
        $this->assertNotNull($vinculo->provisionado_em);
        $this->assertNull($vinculo->ultimo_erro_codigo);

        $this->assertSame(1, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());

        $escoposVinculoEsperados = [
            'organizacoes:provisionar',
            'notas:emitir',
            'notas:consultar',
            'certificados:gerir',
            'organizacoes:gerir',
            'webhooks:gerir',
        ];

        $escoposCredencialEsperados = [
            'notas:emitir',
            'notas:consultar',
            'certificados:gerir',
            'organizacoes:gerir',
            'webhooks:gerir',
        ];

        $this->assertSame($escoposVinculoEsperados, $vinculo->escopos);
        $this->assertSame([
            'nome' => 'Bar Teste',
            'documento' => '11222333000181',
            'usuario_inicial' => ['nome' => 'Dono Inicial', 'email' => $owner->email],
        ], $vinculo->corpo_provisionamento);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->first();
        $this->assertNotSame($segredo, $cru->credencial_secret);
        $this->assertStringNotContainsString($segredo, (string) $cru->credencial_secret);
        $this->assertSame($segredo, Crypt::decryptString($cru->credencial_secret));

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(3, $requisicoes);

        $this->assertSame('revendedor', $requisicoes[0]['principal']);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/organizacoes', $requisicoes[0]['caminho']);
        $this->assertSame('neurabar:org:'.$venue->id, $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('Bar Teste', $requisicoes[0]['corpo']['nome']);
        $this->assertSame('11222333000181', $requisicoes[0]['corpo']['documento']);
        $this->assertSame(['nome' => 'Dono Inicial', 'email' => $owner->email], $requisicoes[0]['corpo']['usuario_inicial']);
        $this->assertEqualsCanonicalizing($escoposVinculoEsperados, $requisicoes[0]['corpo']['escopos']);
        $this->assertContains('organizacoes:provisionar', $requisicoes[0]['corpo']['escopos']);
        $this->assertCount(6, $requisicoes[0]['corpo']['escopos']);

        $this->assertSame('revendedor', $requisicoes[1]['principal']);
        $this->assertSame('POST', $requisicoes[1]['metodo']);
        $this->assertSame("/v1/organizacoes/{$organizacaoUuid}/credenciais", $requisicoes[1]['caminho']);
        $this->assertSame('neurabar:cred:'.$venue->id.':1', $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame('neurabar-integracao', $requisicoes[1]['corpo']['nome']);
        $this->assertEqualsCanonicalizing($escoposCredencialEsperados, $requisicoes[1]['corpo']['escopos']);
        $this->assertNotContains('organizacoes:provisionar', $requisicoes[1]['corpo']['escopos']);
        $this->assertCount(5, $requisicoes[1]['corpo']['escopos']);

        $auditoria = AuditLog::query()->where('action', 'notaflows.vinculo.provisionado')->first();
        $this->assertNotNull($auditoria);
        $this->assertEqualsCanonicalizing(
            ['estado', 'organizacao_uuid', 'credencial_client_id'],
            array_keys($auditoria->after),
        );
        $this->assertCount(3, $auditoria->after);
        $this->assertSame('ativo', $auditoria->after['estado']);
        $this->assertSame($organizacaoUuid, $auditoria->after['organizacao_uuid']);
        $this->assertSame($clientId, $auditoria->after['credencial_client_id']);
        $this->assertStringNotContainsString($segredo, (string) json_encode($auditoria->after));
    }

    public function test_segunda_execucao_e_noop_sem_io(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-NOOP-XYZ';

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, $segredo);

        $primeiro = $this->action()->execute($venue);
        $segundo = $this->action()->execute($venue);

        $this->assertSame($primeiro->id, $segundo->id);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $segundo->estado);
        $this->assertCount(3, $this->fake->requisicoes());
        $this->assertSame(1, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
    }

    public function test_chave_de_idempotencia_do_provisionamento_e_estavel(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-CHAVE-XYZ');

        $this->action()->execute($venue);

        $chaves = array_column($this->fake->requisicoes(), 'chaveIdempotencia');

        $this->assertSame([
            'neurabar:org:'.$venue->id,
            'neurabar:cred:'.$venue->id.':1',
        ], array_slice($chaves, 0, 2));
        $this->assertCount(3, $chaves);
        $this->assertStringStartsWith('neurabar:webhook:', (string) $chaves[2]);

        foreach ($chaves as $chave) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/', $chave);
        }
    }

    public function test_retry_apos_falha_5xx_na_org_reusa_chave_e_corpo(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: Indisponível.',
            503,
            'servico_indisponivel',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame('servico_indisponivel', $e->codigo());
        }

        $pendente = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $pendente->estado);
        $this->assertSame('servico_indisponivel', $pendente->ultimo_erro_codigo);
        $this->assertNull($pendente->organizacao_uuid);
        $this->assertSame('Bar Teste', $pendente->corpo_provisionamento['nome']);

        $venue->update(['name' => 'Nome Alterado']);

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-RETRY-XYZ');

        $vinculo = $this->action()->execute($venue->fresh());
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(4, $requisicoes);
        $this->assertSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
        $this->assertSame('Bar Teste', $requisicoes[1]['corpo']['nome']);
        $this->assertSame('Bar Teste', $vinculo->corpo_provisionamento['nome']);
    }

    public function test_replay_da_organizacao_nao_duplica_linha(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid, 'ativa', 200, ['Idempotent-Replay' => 'true']);
        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-REPLAY-ORG-XYZ');

        $vinculo = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame(1, NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->count());
        $this->assertSame($organizacaoUuid, $vinculo->organizacao_uuid);
    }

    public function test_falha_na_credencial_retoma_do_passo_persistido(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->fake->responder('POST', "/v1/organizacoes/{$organizacaoUuid}/credenciais", new NotaFlowsServidorException(
            'NotaFlows 503 operacao_falhou: Indisponível.',
            503,
            'operacao_falhou',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame('operacao_falhou', $e->codigo());
        }

        $linha = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $linha->estado);
        $this->assertSame($organizacaoUuid, $linha->organizacao_uuid);
        $this->assertSame('operacao_falhou', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->credencial_secret);
        $this->assertCount(2, $this->fake->requisicoes());

        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-RETOMADA-XYZ');

        $vinculo = $this->action()->execute($venue);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(4, $requisicoes);
        $this->assertSame('/v1/organizacoes', $requisicoes[0]['caminho']);
        $this->assertSame("/v1/organizacoes/{$organizacaoUuid}/credenciais", $requisicoes[1]['caminho']);
        $this->assertSame("/v1/organizacoes/{$organizacaoUuid}/credenciais", $requisicoes[2]['caminho']);
        $this->assertSame($requisicoes[1]['chaveIdempotencia'], $requisicoes[2]['chaveIdempotencia']);
    }

    public function test_credencial_sem_segredo_recupera_por_rotacao(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredoRotacionado = 'SEGREDO-ROTACAO-RECUPERA-XYZ';

        NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
        ]);

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsResposta(200, ['dados' => ['client_id' => $clientId, 'segredo_disponivel' => false]]),
        );
        $this->fake->responder(
            'GET',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsResposta(200, ['dados' => [[
                'client_id' => $clientId,
                'nome' => 'neurabar-integracao',
                'escopos' => ['notas:emitir'],
                'revogada_em' => null,
            ]]]),
        );
        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais/{$clientId}/rotacao",
            new NotaFlowsResposta(200, [
                'client_id' => $clientId,
                'client_secret' => $segredoRotacionado,
                'segredo_disponivel' => true,
            ]),
        );

        $vinculo = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($segredoRotacionado, $vinculo->credencial_secret);
        $this->assertSame($clientId, $vinculo->credencial_client_id);
        $this->assertNotNull($vinculo->credencial_rotacionada_em);
        $this->assertNull($vinculo->rotacao_chave);
        $this->assertNull($vinculo->ultimo_erro_codigo);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(4, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('GET', $requisicoes[1]['metodo']);
        $this->assertSame("/v1/organizacoes/{$organizacaoUuid}/credenciais", $requisicoes[1]['caminho']);

        $this->assertSame('POST', $requisicoes[2]['metodo']);
        $this->assertSame("/v1/organizacoes/{$organizacaoUuid}/credenciais/{$clientId}/rotacao", $requisicoes[2]['caminho']);
        $this->assertStringStartsWith('neurabar:rot:'.$venue->id.':', (string) $requisicoes[2]['chaveIdempotencia']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/', (string) $requisicoes[2]['chaveIdempotencia']);
    }

    public function test_409_nome_duplicado_recupera_por_rotacao(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-409-RECUPERA-XYZ';

        NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
        ]);

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsConflitoException(
                'NotaFlows 409 credencial_nome_duplicado: Credencial já existe.',
                409,
                'credencial_nome_duplicado',
                'Credencial já existe.',
            ),
        );
        $this->fake->responder(
            'GET',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsResposta(200, ['dados' => [[
                'client_id' => $clientId,
                'nome' => 'neurabar-integracao',
                'revogada_em' => null,
            ]]]),
        );
        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais/{$clientId}/rotacao",
            new NotaFlowsResposta(200, ['client_secret' => $segredo, 'segredo_disponivel' => true]),
        );

        $vinculo = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame($segredo, $vinculo->credencial_secret);
        $this->assertCount(4, $this->fake->requisicoes());
    }

    public function test_409_chave_idempotencia_reutilizada_incrementa_tentativa_e_reenvia(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-409-CHAVE-RETRY-XYZ';

        $vinculo = NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
            'tentativa_credencial' => 1,
        ]);

        $caminho = "/v1/organizacoes/{$organizacaoUuid}/credenciais";

        $this->fake->responder('POST', $caminho, new NotaFlowsConflitoException(
            'NotaFlows 409 chave_idempotencia_reutilizada: Chave reutilizada com corpo diferente.',
            409,
            'chave_idempotencia_reutilizada',
            'Chave reutilizada com corpo diferente.',
        ));
        $this->fake->responder('POST', $caminho, new NotaFlowsResposta(200, [
            'dados' => ['client_id' => $clientId, 'client_secret' => $segredo],
        ]));

        $resultado = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $resultado->estado);
        $this->assertSame($segredo, $resultado->credencial_secret);
        $this->assertSame(2, $resultado->tentativa_credencial);

        $linha = $vinculo->fresh();
        $this->assertSame(2, $linha->tentativa_credencial);
        $this->assertSame($segredo, $linha->credencial_secret);
        $this->assertNull($linha->ultimo_erro_codigo);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(3, $requisicoes);
        $this->assertSame($caminho, $requisicoes[0]['caminho']);
        $this->assertSame($caminho, $requisicoes[1]['caminho']);
        $this->assertSame('neurabar:cred:'.$venue->id.':1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('neurabar:cred:'.$venue->id.':2', $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame($requisicoes[0]['corpo'], $requisicoes[1]['corpo']);
    }

    public function test_409_chave_idempotencia_reutilizada_persistente_propaga(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();

        $vinculo = NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
            'tentativa_credencial' => 1,
        ]);

        $caminho = "/v1/organizacoes/{$organizacaoUuid}/credenciais";

        for ($tentativa = 0; $tentativa < 2; $tentativa++) {
            $this->fake->responder('POST', $caminho, new NotaFlowsConflitoException(
                'NotaFlows 409 chave_idempotencia_reutilizada: Chave reutilizada com corpo diferente.',
                409,
                'chave_idempotencia_reutilizada',
                'Chave reutilizada com corpo diferente.',
            ));
        }

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame('chave_idempotencia_reutilizada', $e->codigo());
        }

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $linha->estado);
        $this->assertSame(2, $linha->tentativa_credencial);
        $this->assertSame('chave_idempotencia_reutilizada', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->credencial_client_id);
        $this->assertNull($linha->credencial_secret);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('neurabar:cred:'.$venue->id.':1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('neurabar:cred:'.$venue->id.':2', $requisicoes[1]['chaveIdempotencia']);
    }

    public function test_credencial_irrecuperavel_incrementa_tentativa(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $linha = NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
            'tentativa_credencial' => 1,
        ]);

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsResposta(200, ['dados' => ['client_id' => $clientId, 'segredo_disponivel' => false]]),
        );
        $this->fake->responder(
            'GET',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsResposta(200, ['dados' => [[
                'client_id' => $clientId,
                'nome' => 'neurabar-integracao',
                'revogada_em' => '2026-01-01T00:00:00+00:00',
            ]]]),
        );

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('credencial_irrecuperavel', $e->codigo());
        }

        $linha->refresh();
        $this->assertSame(2, $linha->tentativa_credencial);
        $this->assertSame('credencial_irrecuperavel', $linha->ultimo_erro_codigo);
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $linha->estado);

        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-TENTATIVA-2-XYZ');

        $vinculo = $this->action()->execute($venue);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(4, $requisicoes);
        $this->assertSame('neurabar:cred:'.$venue->id.':1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame('neurabar:cred:'.$venue->id.':2', $requisicoes[2]['chaveIdempotencia']);
    }

    public function test_falha_ao_gravar_segredo_nao_loga_segredo_e_recupera(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredoOriginal = 'SEGREDO-ORIGINAL-GRAVAR-XYZ';
        $segredoNovo = 'SEGREDO-ROTACIONADO-NOVO-XYZ';

        NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
        ]);

        $this->responderCredencial($organizacaoUuid, $clientId, $segredoOriginal);

        $falhar = true;
        NotaFlowsOrganizacao::updating(function (NotaFlowsOrganizacao $model) use (&$falhar): void {
            if ($falhar && $model->isDirty('credencial_secret')) {
                $falhar = false;

                throw new QueryException(
                    'saas',
                    'update notaflows_organizacoes set credencial_secret = ?',
                    [],
                    new \RuntimeException('falha simulada ao gravar credencial'),
                );
            }
        });

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava QueryException.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('falha simulada', $e->getMessage());
        }

        $registros = $handler->getRecords();
        $serializado = (string) json_encode(array_map(static fn ($r) => [$r->message, $r->context], $registros));
        $this->assertStringNotContainsString($segredoOriginal, $serializado);

        $critico = collect($registros)->first(fn ($r) => $r->level->value >= 400 && ($r->context['etapa'] ?? null) === 'gravar_credencial');
        $this->assertNotNull($critico, 'Log critical de gravar_credencial ausente.');
        $this->assertSame($venue->id, $critico->context['venue_id'] ?? null);

        $linha = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $linha->estado);
        $this->assertNull($linha->credencial_secret);
        $this->assertNull($linha->rotacao_chave);

        $this->fake->responder(
            'GET',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsResposta(200, ['dados' => [[
                'client_id' => $clientId,
                'nome' => 'neurabar-integracao',
                'revogada_em' => null,
            ]]]),
        );
        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais/{$clientId}/rotacao",
            new NotaFlowsResposta(200, ['client_secret' => $segredoNovo, 'segredo_disponivel' => true]),
        );

        $recuperado = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $recuperado->estado);
        $this->assertSame($segredoNovo, $recuperado->credencial_secret);
        $this->assertNotSame($segredoOriginal, $recuperado->credencial_secret);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(5, $requisicoes);
        $this->assertSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
        $this->assertSame('POST', $requisicoes[1]['metodo']);
        $this->assertSame('GET', $requisicoes[2]['metodo']);
        $this->assertStringStartsWith('neurabar:rot:'.$venue->id.':', (string) $requisicoes[3]['chaveIdempotencia']);
    }

    public function test_nenhum_segredo_em_log_auditlog_ou_ultimo_erro(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $email = 'dono.segredo@example.com';
        [$venue] = $this->criarVenueComOwner([], $email);
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();
        $segredo = 'SEGREDO-VARREDURA-XYZ';

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: Indisponível.',
            503,
            'servico_indisponivel',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $pendente = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame('servico_indisponivel', $pendente->ultimo_erro_codigo);
        $this->assertStringNotContainsString($segredo, (string) $pendente->ultimo_erro_codigo);
        $this->assertStringNotContainsString($email, (string) $pendente->ultimo_erro_codigo);

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, $segredo);

        $vinculo = $this->action()->execute($venue);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertNull($vinculo->fresh()->ultimo_erro_codigo);

        $registros = $handler->getRecords();
        $serializadoLog = (string) json_encode(array_map(static fn ($r) => [$r->message, $r->context], $registros));
        $this->assertStringNotContainsString($segredo, $serializadoLog);
        $this->assertStringNotContainsString($email, $serializadoLog);

        $auditorias = AuditLog::query()->get();
        $this->assertNotEmpty($auditorias);
        $serializadoAuditoria = (string) json_encode($auditorias->toArray());
        $this->assertStringNotContainsString($segredo, $serializadoAuditoria);
        $this->assertStringNotContainsString($email, $serializadoAuditoria);

        foreach ($auditorias as $auditoria) {
            $this->assertEqualsCanonicalizing(
                ['estado', 'organizacao_uuid', 'credencial_client_id'],
                array_keys($auditoria->after),
            );
            $this->assertCount(3, $auditoria->after);
        }
    }

    public function test_transacao_nao_envolve_http(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-TRANSACAO-XYZ');

        $decorador = new class($this->fake) implements NotaFlowsContract
        {
            /** @var list<int> */
            public array $niveis = [];

            public function __construct(private readonly NotaFlowsContract $interno) {}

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
                $this->niveis[] = DB::connection('saas')->transactionLevel();

                return $this->interno->enviar($principal, $metodo, $caminho, $corpo, $chaveIdempotencia, $consulta, $multipart);
            }
        };

        $this->app->instance(NotaFlowsContract::class, $decorador);
        $nivelBase = DB::connection('saas')->transactionLevel();

        $this->action()->execute($venue);

        $this->assertCount(3, $decorador->niveis);

        foreach ($decorador->niveis as $nivel) {
            $this->assertSame($nivelBase, $nivel);
        }
    }

    public function test_provisionar_com_cache_lock_real_nao_trava(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsServidorException(
            'NotaFlows 503 servico_indisponivel: Indisponível.',
            503,
            'servico_indisponivel',
            'Indisponível.',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $lock = Cache::lock('notaflows:vinculo:'.$venue->id, 60);
        $this->assertTrue($lock->get());
        $lock->release();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-LOCK-XYZ');
        $this->action()->execute($venue);

        $lock = Cache::lock('notaflows:vinculo:'.$venue->id, 60);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_venue_inativo_nao_cria_linha_nem_chama_api(): void
    {
        [$venue] = $this->criarVenueComOwner(['active' => false]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('venue_inativo', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
    }

    public function test_sem_documento_falha_fechado(): void
    {
        [$venue] = $this->criarVenueComOwner(['tax_id' => null]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('venue_sem_documento', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
    }

    public function test_cnpj_invalido_falha_fechado(): void
    {
        [$venue] = $this->criarVenueComOwner(['tax_id' => '11.222.333/0001-00']);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('documento_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
    }

    public function test_sem_usuario_inicial_falha_fechado(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Sem Dono',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('usuario_inicial_ausente', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
        $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
    }

    public function test_usuario_inicial_override_e_usado(): void
    {
        $venue = Venue::factory()->create([
            'name' => 'Bar Override',
            'tax_id' => self::CNPJ_VALIDO,
            'active' => true,
        ]);
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-OVERRIDE-XYZ');

        $vinculo = $this->action()->execute($venue, [
            'nome' => 'Usuário Override',
            'email' => 'override@example.com',
        ]);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $vinculo->estado);
        $this->assertSame(
            ['nome' => 'Usuário Override', 'email' => 'override@example.com'],
            $this->fake->requisicoes()[0]['corpo']['usuario_inicial'],
        );
    }

    public function test_lock_ocupado_nao_duplica(): void
    {
        [$venue] = $this->criarVenueComOwner();

        Sleep::fake(true, true);
        $lock = Cache::lock('notaflows:vinculo:'.$venue->id, 60);
        $this->assertTrue($lock->get());

        try {
            try {
                $this->action()->execute($venue);
                $this->fail('Esperava NotaFlowsProvisionamentoException.');
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('provisionamento_em_andamento', $e->codigo());
            }

            $this->assertSame([], $this->fake->requisicoes());
            $this->assertSame(0, NotaFlowsOrganizacao::query()->count());
        } finally {
            $lock->release();
            Sleep::fake(false, false);
            Carbon::setTestNow();
        }
    }

    public function test_estado_suspenso_ou_encerrado_recusa(): void
    {
        foreach (['suspenso', 'encerrado'] as $estado) {
            [$venue] = $this->criarVenueComOwner();

            NotaFlowsOrganizacao::factory()->{$estado}()->create(['venue_id' => $venue->id]);

            try {
                $this->action()->execute($venue);
                $this->fail("Esperava NotaFlowsProvisionamentoException para {$estado}.");
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_organizacao_nao_ativa_nao_avanca(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();

        $this->responderOrganizacao($organizacaoUuid, 'suspensa');

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_nao_ativa', $e->codigo());
        }

        $linha = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $linha->estado);
        $this->assertSame('suspensa', $linha->estado_remoto);
        $this->assertSame('organizacao_nao_ativa', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->organizacao_uuid);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_revendedor_suspenso_nao_altera_estado(): void
    {
        [$venue] = $this->criarVenueComOwner();

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsAcessoNegadoException(
            'NotaFlows 403 revendedor_suspenso: Revendedor suspenso.',
            403,
            'revendedor_suspenso',
            'Revendedor suspenso.',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsAcessoNegadoException.');
        } catch (NotaFlowsAcessoNegadoException $e) {
            $this->assertSame('revendedor_suspenso', $e->codigo());
        }

        $linha = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $linha->estado);
        $this->assertSame('revendedor_suspenso', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->organizacao_uuid);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_422_do_provedor_propaga_sem_avancar(): void
    {
        [$venue] = $this->criarVenueComOwner();

        $this->fake->responder('POST', '/v1/organizacoes', new NotaFlowsValidacaoException(
            'NotaFlows 422 limite_organizacoes: Limite de organizações.',
            422,
            'limite_organizacoes',
            'Limite de organizações.',
        ));

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException $e) {
            $this->assertSame('limite_organizacoes', $e->codigo());
        }

        $linha = NotaFlowsOrganizacao::query()->where('venue_id', $venue->id)->firstOrFail();
        $this->assertSame(NotaFlowsVinculoEstado::Pendente, $linha->estado);
        $this->assertSame('limite_organizacoes', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->organizacao_uuid);
        $this->assertNotNull($linha->corpo_provisionamento);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_escopo_insuficiente_na_credencial_propaga_sem_retry(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();

        $vinculo = NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
        ]);

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsAcessoNegadoException(
                'NotaFlows 403 escopo_insuficiente: O token não concede o escopo necessário.',
                403,
                'escopo_insuficiente',
                'Escopo insuficiente.',
            ),
        );

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsAcessoNegadoException.');
        } catch (NotaFlowsAcessoNegadoException $e) {
            $this->assertSame('escopo_insuficiente', $e->codigo());
        }

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $linha->estado);
        $this->assertSame('escopo_insuficiente', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->credencial_client_id);
        $this->assertNull($linha->credencial_secret);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_vinculo_sem_escopo_propaga_sem_retry(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();

        $vinculo = NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => $organizacaoUuid,
        ]);

        $this->fake->responder(
            'POST',
            "/v1/organizacoes/{$organizacaoUuid}/credenciais",
            new NotaFlowsAcessoNegadoException(
                'NotaFlows 403 vinculo_sem_escopo: vínculo sem o escopo necessário.',
                403,
                'vinculo_sem_escopo',
                'Vínculo sem escopo.',
            ),
        );

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsAcessoNegadoException.');
        } catch (NotaFlowsAcessoNegadoException $e) {
            $this->assertSame('vinculo_sem_escopo', $e->codigo());
        }

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::OrganizacaoCriada, $linha->estado);
        $this->assertSame('vinculo_sem_escopo', $linha->ultimo_erro_codigo);
        $this->assertNull($linha->credencial_client_id);
        $this->assertNull($linha->credencial_secret);
        $this->assertCount(1, $this->fake->requisicoes());
    }

    public function test_chave_da_organizacao_inalterada_para_vinculos_existentes(): void
    {
        [$venue] = $this->criarVenueComOwner();
        $organizacaoUuid = (string) Str::uuid();
        $clientId = (string) Str::uuid();

        NotaFlowsOrganizacao::factory()->pendente()->create([
            'venue_id' => $venue->id,
            'corpo_provisionamento' => [
                'nome' => 'Bar Teste',
                'documento' => '11222333000181',
                'usuario_inicial' => ['nome' => 'Dono Inicial', 'email' => 'owner@example.com'],
            ],
        ]);

        $this->responderOrganizacao($organizacaoUuid);
        $this->responderCredencial($organizacaoUuid, $clientId, 'SEGREDO-CHAVE-LEGADA-XYZ');

        $this->action()->execute($venue);

        $requisicoes = $this->fake->requisicoes();
        $this->assertSame('neurabar:org:'.$venue->id, $requisicoes[0]['chaveIdempotencia']);
    }

    public function test_organizacao_criada_sem_uuid_falha_fechado(): void
    {
        [$venue] = $this->criarVenueComOwner();

        NotaFlowsOrganizacao::factory()->organizacaoCriada()->create([
            'venue_id' => $venue->id,
            'organizacao_uuid' => null,
        ]);

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('organizacao_resposta_invalida', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }
}
