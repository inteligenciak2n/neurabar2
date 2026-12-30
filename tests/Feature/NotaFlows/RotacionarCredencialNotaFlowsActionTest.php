<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\RotacionarCredencialNotaFlowsAction;
use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Enums\NotaFlowsVinculoEstado;
use App\Exceptions\NotaFlows\NotaFlowsConexaoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use App\Models\AuditLog;
use App\Models\NotaFlowsOrganizacao;
use App\Models\Tenant\Venue;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Services\NotaFlows\NotaFlowsTokenManager;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Rotação do segredo da credencial delegada (T2.5).
 *
 * Referência do plano: RotacionarCredencialNotaFlowsActionTest.
 */
class RotacionarCredencialNotaFlowsActionTest extends TestCase
{
    use RefreshAllDatabases;

    private const TOKEN_URL = 'https://api.nota-flows.com/oauth/token';

    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => self::TOKEN_URL,
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function action(): RotacionarCredencialNotaFlowsAction
    {
        return $this->app->make(RotacionarCredencialNotaFlowsAction::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: Venue, 1: NotaFlowsOrganizacao}
     */
    private function criarVinculoAtivo(string $segredo = 'SEGREDO-ANTIGO-XYZ', array $overrides = []): array
    {
        $venue = Venue::factory()->create();

        $vinculo = NotaFlowsOrganizacao::factory()->ativo()->create(array_merge([
            'venue_id' => $venue->id,
            'organizacao_uuid' => (string) Str::uuid(),
            'credencial_client_id' => (string) Str::uuid(),
            'credencial_secret' => $segredo,
        ], $overrides));

        return [$venue, $vinculo];
    }

    private function caminhoRotacao(NotaFlowsOrganizacao $vinculo): string
    {
        return "/v1/organizacoes/{$vinculo->organizacao_uuid}/credenciais/{$vinculo->credencial_client_id}/rotacao";
    }

    public function test_rotacao_grava_novo_segredo_e_audita(): void
    {
        $segredoNovo = 'SEGREDO-ROTACIONADO-NOVO-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo();

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, [
                'client_id' => $vinculo->credencial_client_id,
                'client_secret' => $segredoNovo,
                'segredo_disponivel' => true,
            ]),
        );

        $resultado = $this->action()->execute($venue);

        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $resultado->estado);
        $this->assertSame($segredoNovo, $resultado->credencial_secret);
        $this->assertSame($vinculo->credencial_client_id, $resultado->credencial_client_id);
        $this->assertNotNull($resultado->credencial_rotacionada_em);
        $this->assertNull($resultado->rotacao_chave);
        $this->assertNull($resultado->ultimo_erro_codigo);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->first();
        $this->assertNotSame($segredoNovo, $cru->credencial_secret);
        $this->assertSame($segredoNovo, Crypt::decryptString($cru->credencial_secret));

        $auditoria = AuditLog::query()->where('action', 'notaflows.vinculo.rotacionado')->first();
        $this->assertNotNull($auditoria);
        $this->assertEqualsCanonicalizing(
            ['estado', 'organizacao_uuid', 'credencial_client_id'],
            array_keys($auditoria->after),
        );
        $this->assertCount(3, $auditoria->after);
        $this->assertStringNotContainsString($segredoNovo, (string) json_encode($auditoria->after));

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('revendedor', $requisicoes[0]['principal']);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame($this->caminhoRotacao($vinculo), $requisicoes[0]['caminho']);
        $this->assertStringStartsWith('neurabar:rot:'.$venue->id.':', (string) $requisicoes[0]['chaveIdempotencia']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/', (string) $requisicoes[0]['chaveIdempotencia']);
    }

    public function test_rotacao_invalida_token_em_cache(): void
    {
        Http::preventStrayRequests();

        $segredoAntigo = 'SEGREDO-ANTIGO-CACHE-XYZ';
        $segredoNovo = 'SEGREDO-NOVO-CACHE-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredoAntigo);

        $pedidosToken = [];

        Http::fake(function (Request $request) use (&$pedidosToken) {
            if ($request->url() !== self::TOKEN_URL) {
                $this->fail('URL inesperada: '.$request->url());
            }

            $pedidosToken[] = $request->data();

            return Http::response([
                'access_token' => 'token-'.count($pedidosToken),
                'token_type' => 'Bearer',
                'expires_in' => 900,
            ], 200);
        });

        $tokens = $this->app->make(NotaFlowsTokenManager::class);
        $principalAntigo = NotaFlowsPrincipal::delegado(
            (string) $vinculo->credencial_client_id,
            $segredoAntigo,
            $vinculo->escopos,
        );

        $this->assertSame('token-1', $tokens->token($principalAntigo));
        $this->assertSame('token-1', Cache::store('array')->get($principalAntigo->chaveCache()));
        $this->assertCount(1, $pedidosToken);

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, [
                'client_id' => $vinculo->credencial_client_id,
                'client_secret' => $segredoNovo,
                'segredo_disponivel' => true,
            ]),
        );

        $this->action()->execute($venue);

        $this->assertNull(Cache::store('array')->get($principalAntigo->chaveCache()));

        $principalNovo = NotaFlowsPrincipal::delegado(
            (string) $vinculo->credencial_client_id,
            $segredoNovo,
            $vinculo->escopos,
        );

        $this->assertSame('token-2', $tokens->token($principalNovo));
        $this->assertCount(2, $pedidosToken);
        $this->assertSame($segredoAntigo, $pedidosToken[0]['client_secret']);
        $this->assertSame($segredoNovo, $pedidosToken[1]['client_secret']);
    }

    public function test_falha_de_rede_mantem_segredo_antigo_e_chave(): void
    {
        $segredoAntigo = 'SEGREDO-ANTIGO-REDE-XYZ';
        $segredoNovo = 'SEGREDO-NOVO-REDE-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredoAntigo);

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsConexaoException(
                'NotaFlows conexao: falha de conexão com a API.',
                null,
                'conexao',
                'conexao',
            ),
        );

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConexaoException.');
        } catch (NotaFlowsConexaoException $e) {
            $this->assertSame('conexao', $e->codigo());
        }

        $linha = $vinculo->fresh();
        $this->assertSame($segredoAntigo, $linha->credencial_secret);
        $this->assertNotNull($linha->rotacao_chave);
        $this->assertSame('conexao', $linha->ultimo_erro_codigo);
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $linha->estado);

        $chavePersistida = $linha->rotacao_chave;

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, [
                'client_secret' => $segredoNovo,
                'segredo_disponivel' => true,
            ]),
        );

        $resultado = $this->action()->execute($venue);

        $this->assertSame($segredoNovo, $resultado->credencial_secret);
        $this->assertNull($resultado->rotacao_chave);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertSame($chavePersistida, $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame($chavePersistida, $requisicoes[1]['chaveIdempotencia']);
    }

    public function test_replay_sem_segredo_gera_nova_chave_e_recupera(): void
    {
        $segredoNovo = 'SEGREDO-NOVO-REPLAY-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo();

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, [
                'client_id' => $vinculo->credencial_client_id,
                'segredo_disponivel' => false,
            ]),
        );
        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, [
                'client_id' => $vinculo->credencial_client_id,
                'client_secret' => $segredoNovo,
                'segredo_disponivel' => true,
            ]),
        );

        $resultado = $this->action()->execute($venue);

        $this->assertSame($segredoNovo, $resultado->credencial_secret);
        $this->assertNull($resultado->rotacao_chave);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertNotSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);

        foreach ($requisicoes as $requisicao) {
            $this->assertStringStartsWith('neurabar:rot:'.$venue->id.':', (string) $requisicao['chaveIdempotencia']);
        }
    }

    public function test_rotacao_nao_vaza_segredo_em_log(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $segredoAntigo = 'SEGREDO-ANTIGO-LOG-XYZ';
        $segredoNovo = 'SEGREDO-NOVO-LOG-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredoAntigo);

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, [
                'client_secret' => $segredoNovo,
                'segredo_disponivel' => true,
            ]),
        );

        $this->action()->execute($venue);

        $serializado = (string) json_encode(array_map(
            static fn ($registro) => [$registro->message, $registro->context],
            $handler->getRecords(),
        ));

        $this->assertStringNotContainsString($segredoAntigo, $serializado);
        $this->assertStringNotContainsString($segredoNovo, $serializado);
    }

    public function test_sem_vinculo_falha_fechado(): void
    {
        $venue = Venue::factory()->create();

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('vinculo_inexistente', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_estado_nao_ativo_recusa(): void
    {
        $estados = [
            fn () => NotaFlowsOrganizacao::factory()->pendente(),
            fn () => NotaFlowsOrganizacao::factory()->organizacaoCriada(),
            fn () => NotaFlowsOrganizacao::factory()->suspenso(),
            fn () => NotaFlowsOrganizacao::factory()->encerrado(),
        ];

        foreach ($estados as $indice => $estado) {
            $venue = Venue::factory()->create();
            $estado()->create(['venue_id' => $venue->id]);

            try {
                $this->action()->execute($venue);
                $this->fail("Esperava NotaFlowsProvisionamentoException para o estado {$indice}.");
            } catch (NotaFlowsProvisionamentoException $e) {
                $this->assertSame('vinculo_em_estado_invalido', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_credencial_revogada_nao_apaga_segredo(): void
    {
        $segredoAntigo = 'SEGREDO-ANTIGO-REVOGADA-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredoAntigo);

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsConflitoException(
                'NotaFlows 409 credencial_revogada: Credencial revogada.',
                409,
                'credencial_revogada',
                'Credencial revogada.',
            ),
        );

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame('credencial_revogada', $e->codigo());
        }

        $linha = $vinculo->fresh();
        $this->assertSame(NotaFlowsVinculoEstado::Ativo, $linha->estado);
        $this->assertSame($segredoAntigo, $linha->credencial_secret);
        $this->assertSame('credencial_revogada', $linha->ultimo_erro_codigo);
        $this->assertNotNull($linha->rotacao_chave);

        $cru = DB::connection('saas')->table('notaflows_organizacoes')->where('id', $vinculo->id)->value('credencial_secret');
        $this->assertSame($segredoAntigo, Crypt::decryptString($cru));
    }

    public function test_replay_sem_segredo_duas_vezes_falha(): void
    {
        $segredoAntigo = 'SEGREDO-ANTIGO-DOIS-REPLAYS-XYZ';
        [$venue, $vinculo] = $this->criarVinculoAtivo($segredoAntigo);

        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, ['segredo_disponivel' => false]),
        );
        $this->fake->responder(
            'POST',
            $this->caminhoRotacao($vinculo),
            new NotaFlowsResposta(200, ['segredo_disponivel' => false]),
        );

        try {
            $this->action()->execute($venue);
            $this->fail('Esperava NotaFlowsProvisionamentoException.');
        } catch (NotaFlowsProvisionamentoException $e) {
            $this->assertSame('credencial_resposta_invalida', $e->codigo());
        }

        $linha = $vinculo->fresh();
        $this->assertSame($segredoAntigo, $linha->credencial_secret);
        $this->assertSame('credencial_resposta_invalida', $linha->ultimo_erro_codigo);
        $this->assertNotNull($linha->rotacao_chave);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(2, $requisicoes);
        $this->assertNotSame($requisicoes[0]['chaveIdempotencia'], $requisicoes[1]['chaveIdempotencia']);
    }
}
