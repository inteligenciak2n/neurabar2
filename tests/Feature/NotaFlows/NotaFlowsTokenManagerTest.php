<?php

namespace Tests\Feature\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsPrincipalTipo;
use App\Services\NotaFlows\NotaFlowsTokenManager;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

/**
 * Token OAuth2 client_credentials por principal, cache e single-flight.
 *
 * Referência do plano: NotaFlowsTokenManagerTest.
 */
class NotaFlowsTokenManagerTest extends TestCase
{
    private const TOKEN_URL = 'https://api.nota-flows.com/oauth/token';

    private const CLIENT_ID = 'cliente-revendedor-teste';

    private const CLIENT_SECRET = 'segredo-super-secreto-xyz';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        // Sleeper injetado no container: nenhum teste dorme de verdade.
        $this->app->instance(\Closure::class, static function (int $milissegundos): void {});

        config([
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => self::TOKEN_URL,
            'notaflows.client_id' => self::CLIENT_ID,
            'notaflows.client_secret' => self::CLIENT_SECRET,
            'notaflows.oauth_scope' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.token_margem_segundos' => 60,
            'notaflows.retry_tentativas' => 3,
            'notaflows.retry_base_ms' => 200,
            'notaflows.retry_max_ms' => 5000,
        ]);
    }

    private function manager(): NotaFlowsTokenManager
    {
        return $this->app->make(NotaFlowsTokenManager::class);
    }

    /**
     * @return array{access_token: string, token_type: string, expires_in: int}
     */
    private function corpoToken(string $token = 'token-abc', int $expiresIn = 900): array
    {
        return ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $expiresIn];
    }

    /**
     * @param  callable(Request): mixed  $resposta
     */
    private function fakeToken(callable $resposta): void
    {
        Http::fake(function ($request) use ($resposta) {
            if ($request->url() !== self::TOKEN_URL) {
                $this->fail('Requisição inesperada: '.$request->url());
            }

            return $resposta($request);
        });
    }

    public function test_credencial_vazia_falha_sem_http(): void
    {
        Http::fake();
        config([
            'notaflows.client_id' => null,
            'notaflows.client_secret' => null,
        ]);

        try {
            $this->manager()->token(NotaFlowsPrincipal::revendedor());
            $this->fail('Esperava NotaFlowsConfiguracaoException.');
        } catch (NotaFlowsConfiguracaoException $e) {
            $this->assertSame('nao_configurado', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
            $this->assertStringContainsString('NOTA_FLOWS_CLIENT_ID_REVENDEDOR', $e->getMessage());
            $this->assertStringContainsString('NOTA_FLOWS_CLIENT_SECRET_REVENDEDOR', $e->getMessage());
        }

        try {
            $this->manager()->token(NotaFlowsPrincipal::delegado('', 'segredo'));
            $this->fail('Esperava NotaFlowsConfiguracaoException.');
        } catch (NotaFlowsConfiguracaoException $e) {
            $this->assertSame('nao_configurado', $e->codigo());
        }

        config(['notaflows.token_url' => '', 'notaflows.base_url' => '']);

        try {
            $this->manager()->token(NotaFlowsPrincipal::delegado('cid', 'segredo'));
            $this->fail('Esperava NotaFlowsConfiguracaoException.');
        } catch (NotaFlowsConfiguracaoException $e) {
            $this->assertSame('nao_configurado', $e->codigo());
            $this->assertStringContainsString('NOTA_FLOWS_BASE_URL', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_invalid_client_vira_autenticacao(): void
    {
        $this->fakeToken(fn () => Http::response([
            'error' => 'invalid_client',
            'error_description' => 'Credenciais inválidas.',
        ], 401));

        try {
            $this->manager()->token(NotaFlowsPrincipal::revendedor());
            $this->fail('Esperava NotaFlowsAutenticacaoException.');
        } catch (NotaFlowsAutenticacaoException $e) {
            $this->assertSame(401, $e->status());
            $this->assertSame('invalid_client', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
            $this->assertStringNotContainsString(self::CLIENT_SECRET, $e->getMessage());
        }

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->isForm()
            && $request['grant_type'] === 'client_credentials'
            && $request['client_id'] === self::CLIENT_ID
            && $request['client_secret'] === self::CLIENT_SECRET
            && ! array_key_exists('scope', $request->data()));
    }

    public function test_pedido_de_token_inclui_scope_da_config(): void
    {
        $escopos = 'organizacoes:provisionar notas:emitir notas:consultar';
        config(['notaflows.oauth_scope' => $escopos]);
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-com-scope'), 200));

        $this->assertSame('token-com-scope', $this->manager()->token(NotaFlowsPrincipal::revendedor()));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($escopos) {
            $dados = $request->data();

            return $request->isForm()
                && ($dados['grant_type'] ?? null) === 'client_credentials'
                && ($dados['client_id'] ?? null) === self::CLIENT_ID
                && ($dados['client_secret'] ?? null) === self::CLIENT_SECRET
                && ($dados['scope'] ?? null) === $escopos;
        });
    }

    public function test_pedido_de_token_omite_scope_sem_config(): void
    {
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-sem-scope'), 200));

        $manager = $this->manager();
        $principal = NotaFlowsPrincipal::revendedor();

        foreach ([null, '', '   '] as $semEscopo) {
            Cache::flush();
            config(['notaflows.oauth_scope' => $semEscopo]);

            $this->assertSame('token-sem-scope', $manager->token($principal));
        }

        Http::assertSentCount(3);

        foreach (Http::recorded() as $par) {
            $this->assertFalse(
                array_key_exists('scope', $par[0]->data()),
                'O campo scope não deveria ser enviado quando a config está vazia/ausente.',
            );
        }
    }

    public function test_delegado_envia_somente_seus_escopos(): void
    {
        $escopos = [
            'notas:emitir',
            'notas:consultar',
            'certificados:gerir',
            'organizacoes:gerir',
            'webhooks:gerir',
        ];

        config(['notaflows.oauth_scope' => 'organizacoes:provisionar notas:emitir notas:consultar']);
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-delegado'), 200));

        $principal = NotaFlowsPrincipal::delegado('cliente-delegado', 'segredo-delegado', $escopos);

        $this->assertSame('token-delegado', $this->manager()->token($principal));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($escopos) {
            $dados = $request->data();

            return $request->isForm()
                && ($dados['client_id'] ?? null) === 'cliente-delegado'
                && ($dados['scope'] ?? null) === implode(' ', $escopos)
                && ! str_contains((string) ($dados['scope'] ?? ''), 'organizacoes:provisionar');
        });
    }

    public function test_delegado_sem_escopos_omite_scope(): void
    {
        config(['notaflows.oauth_scope' => 'organizacoes:provisionar notas:emitir notas:consultar']);
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-delegado-sem-escopo'), 200));

        $principal = NotaFlowsPrincipal::delegado('cliente-delegado', 'segredo-delegado');

        $this->assertSame('token-delegado-sem-escopo', $this->manager()->token($principal));

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->isForm()
            && ! array_key_exists('scope', $request->data()));
    }

    public function test_revendedor_continua_enviando_oauth_scope(): void
    {
        $escopos = 'organizacoes:provisionar notas:emitir notas:consultar';
        config(['notaflows.oauth_scope' => $escopos]);
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-revendedor-scope'), 200));

        $principal = NotaFlowsPrincipal::revendedor();
        $this->assertNull($principal->escopos());

        $this->assertSame('token-revendedor-scope', $this->manager()->token($principal));

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->isForm()
            && ($request->data()['scope'] ?? null) === $escopos);
    }

    public function test_resposta_sem_access_token(): void
    {
        $this->fakeToken(fn () => Http::response(['token_type' => 'Bearer', 'expires_in' => 900], 200));

        $principal = NotaFlowsPrincipal::revendedor();

        try {
            $this->manager()->token($principal);
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertNull($e->status());
            $this->assertFalse($e->ehTransitoria());
        }

        $this->assertNull(Cache::store('array')->get($principal->chaveCache()));
    }

    public function test_expires_in_invalido_nao_cacheia(): void
    {
        $corpo = [];
        $this->fakeToken(function () use (&$corpo) {
            return Http::response($corpo, 200);
        });

        $variantes = [
            ['access_token' => 'tok', 'token_type' => 'Bearer'],
            ['access_token' => 'tok', 'token_type' => 'Bearer', 'expires_in' => 0],
            ['access_token' => 'tok', 'token_type' => 'Bearer', 'expires_in' => -30],
            ['access_token' => 'tok', 'token_type' => 'Bearer', 'expires_in' => '900'],
        ];

        $principal = NotaFlowsPrincipal::revendedor();
        $manager = $this->manager();

        foreach ($variantes as $variante) {
            Cache::flush();
            $corpo = $variante;

            try {
                $manager->token($principal);
                $this->fail('Esperava NotaFlowsProtocoloException para '.json_encode($variante));
            } catch (NotaFlowsProtocoloException $e) {
                $this->assertSame('resposta_invalida', $e->codigo());
            }

            $this->assertNull(Cache::store('array')->get($principal->chaveCache()));
        }

        Http::assertSentCount(count($variantes));
    }

    public function test_ttl_menor_que_900_com_margem(): void
    {
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-ttl', 900), 200));

        $this->manager()->token(NotaFlowsPrincipal::revendedor());

        $todos = Cache::store('array')->getStore()->all();
        $item = null;

        foreach ($todos as $chave => $valor) {
            if (str_contains((string) $chave, 'notaflows:token:')) {
                $item = $valor;
            }
        }

        $this->assertNotNull($item, 'Token deveria estar no cache.');
        $ttl = $item['expiresAt'] - now()->getTimestamp();

        $this->assertGreaterThanOrEqual(838, $ttl);
        $this->assertLessThanOrEqual(841, $ttl);
        $this->assertLessThan(900, $ttl);
    }

    public function test_expires_in_menor_que_margem_nao_cacheia(): void
    {
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-curto', 30), 200));

        $principal = NotaFlowsPrincipal::revendedor();
        $manager = $this->manager();

        $this->assertSame('token-curto', $manager->token($principal));
        $this->assertNull(Cache::store('array')->get($principal->chaveCache()));

        $this->assertSame('token-curto', $manager->token($principal));
        Http::assertSentCount(2);
    }

    public function test_segunda_chamada_usa_cache(): void
    {
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-cacheado'), 200));

        $principal = NotaFlowsPrincipal::revendedor();
        $manager = $this->manager();

        $this->assertSame('token-cacheado', $manager->token($principal));
        $this->assertSame('token-cacheado', $manager->token($principal));

        Http::assertSentCount(1);
        $this->assertSame('token-cacheado', Cache::store('array')->get($principal->chaveCache()));
    }

    public function test_tokens_de_principals_distintos_nao_se_misturam(): void
    {
        $this->fakeToken(function ($request) {
            $clientId = (string) $request['client_id'];

            return Http::response($this->corpoToken('token-'.$clientId), 200);
        });

        $revendedor = NotaFlowsPrincipal::revendedor();
        $delegado = NotaFlowsPrincipal::delegado('cliente-delegado', 'segredo-delegado');

        $this->assertSame(NotaFlowsPrincipalTipo::Revendedor, $revendedor->tipo());
        $this->assertSame('revendedor', $revendedor->rotulo());
        $this->assertSame(self::CLIENT_ID, $revendedor->clientId());
        $this->assertSame(self::CLIENT_SECRET, $revendedor->clientSecret());

        $this->assertSame(NotaFlowsPrincipalTipo::Delegado, $delegado->tipo());
        $this->assertSame('delegado:'.substr(hash('sha256', 'cliente-delegado'), 0, 8), $delegado->rotulo());
        $this->assertSame('cliente-delegado', $delegado->clientId());
        $this->assertSame('segredo-delegado', $delegado->clientSecret());

        $this->assertNotSame($revendedor->chaveCache(), $delegado->chaveCache());
        $this->assertStringContainsString('notaflows:token:', $revendedor->chaveCache());
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $revendedor->chaveCache());
        $this->assertStringNotContainsString('segredo-delegado', $delegado->chaveCache());

        $manager = $this->manager();

        $this->assertSame('token-'.self::CLIENT_ID, $manager->token($revendedor));
        $this->assertSame('token-cliente-delegado', $manager->token($delegado));
        $this->assertSame('token-'.self::CLIENT_ID, $manager->token($revendedor));
        $this->assertSame('token-cliente-delegado', $manager->token($delegado));

        Http::assertSentCount(2);
        $this->assertSame('token-'.self::CLIENT_ID, Cache::store('array')->get($revendedor->chaveCache()));
        $this->assertSame('token-cliente-delegado', Cache::store('array')->get($delegado->chaveCache()));
    }

    public function test_invalidar_forca_novo_token(): void
    {
        $chamadas = 0;
        $this->fakeToken(function () use (&$chamadas) {
            $chamadas++;

            return Http::response($this->corpoToken('token-'.$chamadas), 200);
        });

        $principal = NotaFlowsPrincipal::revendedor();
        $manager = $this->manager();

        $this->assertSame('token-1', $manager->token($principal));

        $manager->invalidar($principal);

        $this->assertNull(Cache::store('array')->get($principal->chaveCache()));
        $this->assertSame('token-2', $manager->token($principal));
        Http::assertSentCount(2);
    }

    public function test_chave_de_cache_e_valores_nao_contem_secret(): void
    {
        $this->fakeToken(fn () => Http::response($this->corpoToken('token-sem-segredo'), 200));

        $principal = NotaFlowsPrincipal::revendedor();
        $this->manager()->token($principal);

        $todos = Cache::store('array')->getStore()->all();
        $this->assertNotEmpty($todos);

        foreach ($todos as $chave => $item) {
            $this->assertStringNotContainsString(self::CLIENT_SECRET, (string) $chave);
            $this->assertStringNotContainsString(self::CLIENT_SECRET, serialize($item));
        }

        $this->assertStringContainsString('notaflows:token:', implode(',', array_keys($todos)));
        $this->assertSame('token-sem-segredo', Cache::store('array')->get($principal->chaveCache()));
    }

    public function test_lock_evita_dois_posts_concorrentes(): void
    {
        $principal = NotaFlowsPrincipal::revendedor();
        $manager = $this->manager();

        $posts = 0;
        $this->fakeToken(function () use (&$posts) {
            $posts++;
            $this->assertSame(1, $posts, 'O lock deveria evitar um segundo POST /oauth/token.');

            return Http::response($this->corpoToken('token-concorrente'), 200);
        });

        $executouConcorrente = false;

        Event::listen(CacheMissed::class, function (CacheMissed $evento) use (&$executouConcorrente, $manager, $principal): void {
            if ($executouConcorrente || $evento->key !== $principal->chaveCache()) {
                return;
            }

            $executouConcorrente = true;

            // Simula outro worker: adquire o lock, pede o token e grava no cache
            // enquanto o primeiro ainda está entre o miss e a aquisição do lock.
            $this->assertSame('token-concorrente', $manager->token($principal));
        });

        $this->assertSame('token-concorrente', $manager->token($principal));
        $this->assertTrue($executouConcorrente);
        $this->assertSame(1, $posts);
        Http::assertSentCount(1);
    }

    public function test_principal_nao_serializa_e_mascara_secret(): void
    {
        $principal = NotaFlowsPrincipal::delegado('cid-teste', 'SECRET-MASCARAR-123');

        try {
            serialize($principal);
            $this->fail('serialize() deveria lançar LogicException.');
        } catch (LogicException) {
            // esperado
        }

        $this->assertStringNotContainsString('SECRET-MASCARAR-123', print_r($principal, true));
        $this->assertStringNotContainsString('SECRET-MASCARAR-123', json_encode($principal));

        ob_start();
        var_dump($principal);
        $dump = (string) ob_get_clean();

        $this->assertStringNotContainsString('SECRET-MASCARAR-123', $dump);
        $this->assertSame('SECRET-MASCARAR-123', $principal->clientSecret());
    }
}
