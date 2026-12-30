<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Driver real do contrato NotaFlows: validação local, retry seguro,
 * renovação por 401, Idempotency-Key, multipart e logs sem segredos.
 *
 * Referência do plano: Tests\Feature\NotaFlows\NotaFlowsClientTest.
 */
class NotaFlowsClientTest extends TestCase
{
    private const BASE_URL = 'https://api.nota-flows.com';

    private const TOKEN_URL = 'https://api.nota-flows.com/oauth/token';

    private const CLIENT_ID = 'cliente-revendedor-cliente';

    private const CLIENT_SECRET = 'segredo-cliente-cliente-xyz';

    /**
     * @var list<int>
     */
    private array $dormidas = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        $dormidas = &$this->dormidas;
        $this->app->instance(\Closure::class, static function (int $milissegundos) use (&$dormidas): void {
            $dormidas[] = $milissegundos;
        });

        config([
            'notaflows.driver' => 'real',
            'notaflows.base_url' => self::BASE_URL,
            'notaflows.token_url' => self::TOKEN_URL,
            'notaflows.api_prefix' => '/api',
            'notaflows.client_id' => self::CLIENT_ID,
            'notaflows.client_secret' => self::CLIENT_SECRET,
            'notaflows.cache_store' => 'array',
            'notaflows.timeout_segundos' => 30,
            'notaflows.connect_timeout_segundos' => 5,
            'notaflows.retry_tentativas' => 3,
            'notaflows.retry_base_ms' => 200,
            'notaflows.retry_max_ms' => 5000,
            'notaflows.token_margem_segundos' => 60,
        ]);
    }

    private function clienteReal(): NotaFlowsContract
    {
        return $this->app->make(NotaFlowsContract::class);
    }

    /**
     * @param  callable(Request): mixed  $api
     * @param  callable(Request): mixed|null  $token
     */
    private function fakeHttp(callable $api, ?callable $token = null): void
    {
        $token ??= fn () => Http::response([
            'access_token' => 'token-revendedor',
            'token_type' => 'Bearer',
            'expires_in' => 900,
        ], 200);

        Http::fake(function (Request $request) use ($api, $token) {
            if ($request->url() === self::TOKEN_URL) {
                return $token($request);
            }

            if (str_starts_with($request->url(), self::BASE_URL.'/api/')) {
                return $api($request);
            }

            $this->fail('URL inesperada: '.$request->url());
        });
    }

    /**
     * @return list<Request>
     */
    private function requisicoesApi(): array
    {
        $requisicoes = [];

        foreach (Http::recorded() as $par) {
            $request = $par[0];

            if (str_starts_with($request->url(), self::BASE_URL.'/api/')) {
                $requisicoes[] = $request;
            }
        }

        return $requisicoes;
    }

    /**
     * @return list<Request>
     */
    private function requisicoesToken(): array
    {
        $requisicoes = [];

        foreach (Http::recorded() as $par) {
            $request = $par[0];

            if ($request->url() === self::TOKEN_URL) {
                $requisicoes[] = $request;
            }
        }

        return $requisicoes;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rotasQueExigemChaveProvider(): array
    {
        return [
            'certificados' => ['/v1/certificados'],
            'certificados substituir' => ['/v1/certificados/ref-123/substituir'],
            'emitentes' => ['/v1/emitentes'],
            'emitentes series' => ['/v1/emitentes/ref-123/series'],
            'clientes' => ['/v1/clientes'],
            'produtos' => ['/v1/produtos'],
            'webhooks' => ['/v1/webhooks'],
            'organizacoes' => ['/v1/organizacoes'],
            'organizacoes credenciais' => ['/v1/organizacoes/11111111-1111-4111-8111-111111111111/credenciais'],
            'organizacoes rotacao' => ['/v1/organizacoes/11111111-1111-4111-8111-111111111111/credenciais/22222222-2222-4222-8222-222222222222/rotacao'],
        ];
    }

    #[DataProvider('rotasQueExigemChaveProvider')]
    public function test_rota_de_configuracao_sem_chave_nao_envia(string $rota): void
    {
        $this->fakeHttp(function (): void {
            $this->fail('Nenhuma requisição deveria ser enviada sem Idempotency-Key.');
        });

        try {
            $this->clienteReal()->enviar(NotaFlowsPrincipal::revendedor(), 'POST', $rota, ['teste' => true]);
            $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('chave_idempotencia_ausente', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
        }

        Http::assertNothingSent();
    }

    public function test_chave_fora_do_formato_nao_envia(): void
    {
        $this->fakeHttp(function (): void {
            $this->fail('Nenhuma requisição deveria ser enviada com chave inválida.');
        });

        $cliente = $this->clienteReal();

        foreach (['abc', 'chave com espaço', str_repeat('a', 129), '   '] as $invalida) {
            try {
                $cliente->enviar(
                    NotaFlowsPrincipal::revendedor(),
                    'POST',
                    '/v1/webhooks',
                    ['url' => 'https://bar.test/hook'],
                    $invalida,
                );
                $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('chave_idempotencia_invalida', $e->codigo());
            }
        }

        Http::assertNothingSent();
    }

    public function test_caminho_invalido_nao_envia(): void
    {
        $this->fakeHttp(function (): void {
            $this->fail('Nenhuma requisição deveria ser enviada com caminho inválido.');
        });

        $cliente = $this->clienteReal();

        foreach (['/v2/x', '/v1/../x', 'https://x', '/v1/x?y=1'] as $caminho) {
            try {
                $cliente->enviar(NotaFlowsPrincipal::revendedor(), 'GET', $caminho);
                $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('requisicao_invalida', $e->codigo());
            }
        }

        Http::assertNothingSent();
    }

    public function test_corpo_e_multipart_exclusivos(): void
    {
        $this->fakeHttp(function (): void {
            $this->fail('Nenhuma requisição deveria ser enviada com corpo e multipart juntos.');
        });

        try {
            $this->clienteReal()->enviar(
                NotaFlowsPrincipal::revendedor(),
                'POST',
                '/v1/webhooks',
                ['url' => 'https://bar.test/hook'],
                'chave-valida-123',
                [],
                [['name' => 'arquivo', 'contents' => 'conteudo']],
            );
            $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('requisicao_invalida', $e->codigo());
        }

        Http::assertNothingSent();
    }

    public function test_401_renova_token_e_repete_uma_vez(): void
    {
        $chamadasApi = 0;
        $chamadasToken = 0;

        $this->fakeHttp(
            function () use (&$chamadasApi) {
                $chamadasApi++;

                if ($chamadasApi === 1) {
                    return Http::response(
                        ['titulo' => 'Token expirado', 'status' => 401],
                        401,
                        ['Content-Type' => 'application/problem+json'],
                    );
                }

                return Http::response(['id' => 'wh-1'], 200);
            },
            function () use (&$chamadasToken) {
                $chamadasToken++;

                return Http::response([
                    'access_token' => 'token-'.$chamadasToken,
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            },
        );

        $resposta = $this->clienteReal()->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            '/v1/webhooks',
            ['url' => 'https://bar.test/hook'],
            'chave-renovacao-123',
        );

        $this->assertSame(200, $resposta->status());
        $this->assertSame(['id' => 'wh-1'], $resposta->json());

        $requisicoes = $this->requisicoesApi();
        $this->assertCount(2, $requisicoes);
        $this->assertSame(['chave-renovacao-123'], $requisicoes[0]->header('Idempotency-Key'));
        $this->assertSame(['chave-renovacao-123'], $requisicoes[1]->header('Idempotency-Key'));
        $this->assertSame(['Bearer token-1'], $requisicoes[0]->header('Authorization'));
        $this->assertSame(['Bearer token-2'], $requisicoes[1]->header('Authorization'));
        $this->assertCount(2, $this->requisicoesToken());
    }

    public function test_401_persistente_nao_entra_em_loop(): void
    {
        $chamadasToken = 0;

        $this->fakeHttp(
            fn () => Http::response([], 401),
            function () use (&$chamadasToken) {
                $chamadasToken++;

                return Http::response([
                    'access_token' => 'token-'.$chamadasToken,
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            },
        );

        try {
            $this->clienteReal()->enviar(
                NotaFlowsPrincipal::revendedor(),
                'GET',
                '/v1/revendedor/organizacoes',
            );
            $this->fail('Esperava NotaFlowsAutenticacaoException.');
        } catch (NotaFlowsAutenticacaoException $e) {
            $this->assertSame(401, $e->status());
            $this->assertSame('nao_autenticado', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
        }

        $this->assertCount(2, $this->requisicoesApi());
        $this->assertCount(2, $this->requisicoesToken());
    }

    public function test_post_sem_chave_nao_e_repetido(): void
    {
        $this->fakeHttp(fn () => Http::response(
            ['titulo' => 'Indisponível', 'status' => 503, 'codigo' => 'servico_indisponivel'],
            503,
            ['Content-Type' => 'application/problem+json'],
        ));

        try {
            $this->clienteReal()->enviar(
                NotaFlowsPrincipal::revendedor(),
                'POST',
                '/v1/rota-sem-chave-teste',
                ['ambiente' => 'homologacao'],
            );
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame(503, $e->status());
            $this->assertSame('servico_indisponivel', $e->codigo());
            $this->assertTrue($e->ehTransitoria());
        }

        $this->assertCount(1, $this->requisicoesApi());
        $this->assertSame([], $this->dormidas);
    }

    public function test_post_com_chave_repete_em_503_com_mesma_chave_e_corpo(): void
    {
        $chamadas = 0;

        $this->fakeHttp(function () use (&$chamadas) {
            $chamadas++;

            if ($chamadas < 3) {
                return Http::response(
                    ['titulo' => 'Indisponível', 'status' => 503, 'codigo' => 'servico_indisponivel'],
                    503,
                    ['Content-Type' => 'application/problem+json'],
                );
            }

            return Http::response(['id' => 'wh-ok'], 200);
        });

        $resposta = $this->clienteReal()->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            '/v1/webhooks',
            ['url' => 'https://bar.test/hook', 'eventos' => ['nota.autorizada']],
            'chave-repeticao-123',
        );

        $this->assertSame(200, $resposta->status());
        $this->assertSame(['id' => 'wh-ok'], $resposta->json());

        $requisicoes = $this->requisicoesApi();
        $this->assertCount(3, $requisicoes);

        foreach ($requisicoes as $requisicao) {
            $this->assertSame(['chave-repeticao-123'], $requisicao->header('Idempotency-Key'));
            $this->assertSame($requisicoes[0]->body(), $requisicao->body());
        }

        $this->assertCount(2, $this->dormidas);

        foreach ($this->dormidas as $dormida) {
            $this->assertGreaterThan(0, $dormida);
            $this->assertLessThanOrEqual(5000, $dormida);
        }
    }

    public function test_get_repete_em_falha_de_conexao(): void
    {
        $chamadas = 0;

        $this->fakeHttp(function () use (&$chamadas) {
            $chamadas++;

            if ($chamadas === 1) {
                throw new ConnectionException('timeout simulado');
            }

            return Http::response(['dados' => []], 200);
        });

        $resposta = $this->clienteReal()->enviar(
            NotaFlowsPrincipal::revendedor(),
            'GET',
            '/v1/revendedor/organizacoes',
        );

        $this->assertSame(200, $resposta->status());
        $this->assertSame(2, $chamadas);
        $this->assertCount(1, $this->dormidas);
        $this->assertGreaterThan(0, $this->dormidas[0]);
    }

    public function test_500_nao_e_repetido(): void
    {
        $this->fakeHttp(fn () => Http::response(
            ['titulo' => 'Erro interno', 'status' => 500, 'codigo' => 'erro_interno'],
            500,
            ['Content-Type' => 'application/problem+json'],
        ));

        try {
            $this->clienteReal()->enviar(
                NotaFlowsPrincipal::revendedor(),
                'GET',
                '/v1/revendedor/organizacoes',
            );
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame(500, $e->status());
            $this->assertSame('erro_interno', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
        }

        $this->assertCount(1, $this->requisicoesApi());
        $this->assertSame([], $this->dormidas);
    }

    public function test_429_respeita_retry_after_com_teto(): void
    {
        $chamadas = 0;

        $this->fakeHttp(function () use (&$chamadas) {
            $chamadas++;

            if ($chamadas === 1) {
                return Http::response(
                    ['titulo' => 'Muitas requisições', 'status' => 429],
                    429,
                    ['Content-Type' => 'application/problem+json', 'Retry-After' => '1'],
                );
            }

            if ($chamadas === 2) {
                return Http::response(
                    ['titulo' => 'Muitas requisições', 'status' => 429],
                    429,
                    ['Content-Type' => 'application/problem+json', 'Retry-After' => '999'],
                );
            }

            return Http::response(['dados' => []], 200);
        });

        $resposta = $this->clienteReal()->enviar(
            NotaFlowsPrincipal::revendedor(),
            'GET',
            '/v1/revendedor/organizacoes',
        );

        $this->assertSame(200, $resposta->status());
        $this->assertSame([1000, 5000], $this->dormidas);
        $this->assertCount(3, $this->requisicoesApi());
    }

    public function test_esgotar_tentativas_lanca_ultima_excecao(): void
    {
        $codigos = ['primeira', 'segunda', 'terceira'];
        $chamadas = 0;

        $this->fakeHttp(function () use (&$chamadas, $codigos) {
            $codigo = $codigos[$chamadas] ?? 'extra';
            $chamadas++;

            return Http::response(
                ['titulo' => 'Indisponível', 'status' => 503, 'codigo' => $codigo],
                503,
                ['Content-Type' => 'application/problem+json'],
            );
        });

        try {
            $this->clienteReal()->enviar(
                NotaFlowsPrincipal::revendedor(),
                'GET',
                '/v1/revendedor/organizacoes',
            );
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException $e) {
            $this->assertSame(503, $e->status());
            $this->assertSame('terceira', $e->codigo());
        }

        $this->assertCount(3, $this->requisicoesApi());
        $this->assertCount(2, $this->dormidas);
    }

    public function test_409_em_andamento_repete_mas_reutilizada_nao(): void
    {
        $chamadas = 0;

        $this->fakeHttp(function () use (&$chamadas) {
            $chamadas++;

            return match ($chamadas) {
                1 => Http::response(
                    ['titulo' => 'Em andamento', 'status' => 409, 'codigo' => 'operacao_em_andamento'],
                    409,
                    ['Content-Type' => 'application/problem+json', 'Retry-After' => '1'],
                ),
                2 => Http::response(['id' => 'wh-1'], 200),
                default => Http::response(
                    ['titulo' => 'Reutilizada', 'status' => 409, 'codigo' => 'chave_idempotencia_reutilizada'],
                    409,
                    ['Content-Type' => 'application/problem+json'],
                ),
            };
        });

        $cliente = $this->clienteReal();

        $resposta = $cliente->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            '/v1/webhooks',
            ['url' => 'https://bar.test/hook'],
            'chave-em-andamento-1',
        );

        $this->assertSame(200, $resposta->status());
        $this->assertSame([1000], $this->dormidas);
        $this->assertCount(2, $this->requisicoesApi());

        try {
            $cliente->enviar(
                NotaFlowsPrincipal::revendedor(),
                'POST',
                '/v1/webhooks',
                ['url' => 'https://bar.test/outro'],
                'chave-reutilizada-2',
            );
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame(409, $e->status());
            $this->assertSame('chave_idempotencia_reutilizada', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
        }

        $this->assertSame([1000], $this->dormidas);
        $this->assertCount(3, $this->requisicoesApi());
    }

    public function test_replay_idempotente_e_sucesso_sinalizado(): void
    {
        $this->fakeHttp(fn () => Http::response(
            ['id' => 'wh-1'],
            200,
            ['Idempotent-Replay' => 'true'],
        ));

        $resposta = $this->clienteReal()->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            '/v1/webhooks',
            ['url' => 'https://bar.test/hook'],
            'chave-replay-12345',
        );

        $this->assertSame(200, $resposta->status());
        $this->assertSame(['id' => 'wh-1'], $resposta->json());
        $this->assertTrue($resposta->ehReplayIdempotente());
        $this->assertSame('true', $resposta->cabecalho('Idempotent-Replay'));
        $this->assertSame('true', $resposta->cabecalho('idempotent-replay'));
    }

    public function test_status_e_publico_sem_token(): void
    {
        $this->fakeHttp(fn () => Http::response(['status' => 'operacional'], 200));

        $dados = $this->clienteReal()->status();

        $this->assertSame(['status' => 'operacional'], $dados);
        $this->assertCount(0, $this->requisicoesToken());
        Http::assertSentCount(1);

        $requisicao = $this->requisicoesApi()[0];
        $this->assertSame(self::BASE_URL.'/api/v1/status', $requisicao->url());
        $this->assertFalse($requisicao->hasHeader('Authorization'));
        $this->assertSame('GET', $requisicao->method());
    }

    public function test_multipart_e_enviado_como_partes(): void
    {
        $this->fakeHttp(fn () => Http::response(['id' => 'cert-1'], 200));

        $resposta = $this->clienteReal()->enviar(
            NotaFlowsPrincipal::revendedor(),
            'POST',
            '/v1/certificados',
            [],
            'chave-multipart-123',
            [],
            [
                ['name' => 'arquivo', 'contents' => 'PFX-BYTES-XYZ', 'filename' => 'cert.pfx'],
                ['name' => 'senha', 'contents' => 'senha-super-secreta'],
            ],
        );

        $this->assertSame(200, $resposta->status());
        $this->assertCount(1, $this->requisicoesApi());

        $requisicao = $this->requisicoesApi()[0];
        $contentType = $requisicao->header('Content-Type')[0] ?? '';
        $corpo = $requisicao->body();

        $this->assertStringStartsWith('multipart/form-data', $contentType);
        $this->assertFalse($requisicao->isJson());
        $this->assertStringContainsString('name="arquivo"', $corpo);
        $this->assertStringContainsString('filename="cert.pfx"', $corpo);
        $this->assertStringContainsString('PFX-BYTES-XYZ', $corpo);
        $this->assertStringContainsString('name="senha"', $corpo);
        $this->assertStringContainsString('senha-super-secreta', $corpo);
        $this->assertStringNotContainsString('"senha":"senha-super-secreta"', $corpo);
    }

    public function test_log_nao_contem_segredos_nem_corpo(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$handler])));

        $jaDeu401 = false;

        $this->fakeHttp(
            function (Request $request) use (&$jaDeu401) {
                $url = $request->url();

                if ($url === self::BASE_URL.'/api/v1/status') {
                    return Http::response(['status' => 'operacional'], 200);
                }

                if (str_starts_with($url, self::BASE_URL.'/api/v1/revendedor/organizacoes')) {
                    if (str_contains($url, '?')) {
                        return Http::response(['dados' => []], 200);
                    }

                    return Http::response(
                        ['titulo' => 'Indisponível', 'status' => 503, 'codigo' => 'servico_indisponivel'],
                        503,
                        ['Content-Type' => 'application/problem+json'],
                    );
                }

                if ($url === self::BASE_URL.'/api/v1/certificados') {
                    return Http::response(['id' => 'cert-1'], 200);
                }

                if ($url === self::BASE_URL.'/api/v1/webhooks') {
                    $chave = $request->header('Idempotency-Key')[0] ?? '';

                    if ($chave === 'chave-log-sucesso-1') {
                        return Http::response(['id' => 'wh-1'], 200);
                    }

                    if ($chave === 'chave-log-401-1') {
                        if (! $jaDeu401) {
                            $jaDeu401 = true;

                            return Http::response(
                                ['titulo' => 'Não autenticado', 'status' => 401, 'detalhe' => 'DETALHE-401-XYZ'],
                                401,
                                ['Content-Type' => 'application/problem+json'],
                            );
                        }

                        return Http::response(
                            [
                                'titulo' => 'Validação',
                                'status' => 422,
                                'codigo' => 'validacao',
                                'detalhe' => 'DETALHE-422-XYZ',
                                'erros' => ['campo' => ['ERRO-CAMPO-XYZ']],
                            ],
                            422,
                            ['Content-Type' => 'application/problem+json'],
                        );
                    }
                }

                $this->fail('Cenário não previsto para '.$request->method().' '.$url);
            },
            fn () => Http::response([
                'access_token' => 'TOKEN-LOG-SECRETO-XYZ',
                'token_type' => 'Bearer',
                'expires_in' => 900,
            ], 200),
        );

        $cliente = $this->clienteReal();
        $principal = NotaFlowsPrincipal::delegado('cliente-log-123', self::CLIENT_SECRET);

        $cliente->status();

        $cliente->enviar(
            $principal,
            'GET',
            '/v1/revendedor/organizacoes',
            [],
            null,
            ['token' => 'QUERY-SENSIVEL-XYZ'],
        );

        $cliente->enviar(
            $principal,
            'POST',
            '/v1/webhooks',
            ['url' => 'https://bar.test/hook', 'segredo_corpo' => 'CORPO-SENSIVEL-XYZ'],
            'chave-log-sucesso-1',
        );

        $cliente->enviar(
            $principal,
            'POST',
            '/v1/certificados',
            [],
            'chave-log-cert-1',
            [],
            [
                ['name' => 'arquivo', 'contents' => 'PFX-CONTEUDO-XYZ', 'filename' => 'cert.pfx'],
                ['name' => 'senha', 'contents' => 'SENHA-PFX-XYZ'],
            ],
        );

        try {
            $cliente->enviar(
                $principal,
                'POST',
                '/v1/webhooks',
                ['url' => 'https://bar.test/hook'],
                'chave-log-401-1',
            );
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException $e) {
            $this->assertSame('validacao', $e->codigo());
        }

        try {
            $cliente->enviar($principal, 'GET', '/v1/revendedor/organizacoes');
            $this->fail('Esperava NotaFlowsServidorException.');
        } catch (NotaFlowsServidorException) {
            // esperado
        }

        $registros = $handler->getRecords();
        $this->assertNotEmpty($registros);

        $senssiveis = [
            self::CLIENT_SECRET,
            'TOKEN-LOG-SECRETO-XYZ',
            'QUERY-SENSIVEL-XYZ',
            'CORPO-SENSIVEL-XYZ',
            'PFX-CONTEUDO-XYZ',
            'SENHA-PFX-XYZ',
            'DETALHE-401-XYZ',
            'DETALHE-422-XYZ',
            'ERRO-CAMPO-XYZ',
        ];

        $linhas = 0;

        foreach ($registros as $registro) {
            $texto = $registro->message.' '.json_encode($registro->context);

            foreach ($senssiveis as $sensivel) {
                $this->assertStringNotContainsString($sensivel, $texto, 'Log vazou conteúdo sensível.');
            }

            if ($registro->message === 'notaflows.request') {
                $linhas++;
                $contexto = $registro->context;

                foreach (['metodo', 'caminho', 'status', 'duracao_ms', 'tentativa', 'principal'] as $campo) {
                    $this->assertArrayHasKey($campo, $contexto);
                }

                $this->assertStringNotContainsString('?', (string) $contexto['caminho']);
                $this->assertStringNotContainsString('TOKEN-LOG-SECRETO-XYZ', (string) $contexto['principal']);
            }
        }

        $this->assertSame(9, $linhas);
    }

    public function test_principais_distintos_usam_tokens_distintos(): void
    {
        $this->fakeHttp(
            fn () => Http::response(['dados' => []], 200),
            fn (Request $request) => Http::response([
                'access_token' => 'token-'.$request['client_id'],
                'token_type' => 'Bearer',
                'expires_in' => 900,
            ], 200),
        );

        $cliente = $this->clienteReal();
        $revendedor = NotaFlowsPrincipal::revendedor();
        $delegado = NotaFlowsPrincipal::delegado('cliente-delegado-log', 'segredo-delegado-log');

        $cliente->enviar($revendedor, 'GET', '/v1/revendedor/organizacoes');
        $cliente->enviar($delegado, 'GET', '/v1/revendedor/organizacoes');

        $requisicoes = $this->requisicoesApi();
        $this->assertCount(2, $requisicoes);

        $this->assertSame(['Bearer token-'.self::CLIENT_ID], $requisicoes[0]->header('Authorization'));
        $this->assertSame(['Bearer token-cliente-delegado-log'], $requisicoes[1]->header('Authorization'));
        $this->assertNotSame(
            $requisicoes[0]->header('Authorization'),
            $requisicoes[1]->header('Authorization'),
        );

        $tokens = $this->requisicoesToken();
        $this->assertCount(2, $tokens);
        $this->assertSame(self::CLIENT_ID, $tokens[0]['client_id']);
        $this->assertSame('cliente-delegado-log', $tokens[1]['client_id']);
    }

    public function test_url_final_inclui_prefixo_api_e_token_fica_fora(): void
    {
        $this->fakeHttp(fn () => Http::response(['dados' => []], 200));

        $this->clienteReal()->enviar(
            NotaFlowsPrincipal::revendedor(),
            'GET',
            '/v1/revendedor/organizacoes',
        );

        $tokens = $this->requisicoesToken();
        $this->assertCount(1, $tokens);
        $this->assertSame(self::BASE_URL.'/oauth/token', $tokens[0]->url());
        $this->assertStringNotContainsString('/api/oauth', $tokens[0]->url());

        $api = $this->requisicoesApi();
        $this->assertCount(1, $api);
        $this->assertSame(self::BASE_URL.'/api/v1/revendedor/organizacoes', $api[0]->url());
        $this->assertSame(['application/json'], $api[0]->header('Accept'));
        $this->assertSame(['Neurabar/dev notaflows-contrato/2.0.0'], $api[0]->header('User-Agent'));
    }

    public function test_listar_organizacoes_do_revendedor_usa_principal_revendedor(): void
    {
        $this->fakeHttp(fn () => Http::response(['dados' => [['uuid' => 'org-1']]], 200));

        $dados = $this->clienteReal()->listarOrganizacoesDoRevendedor();

        $this->assertSame(['dados' => [['uuid' => 'org-1']]], $dados);
        $this->assertCount(1, $this->requisicoesApi());
        $this->assertSame(
            self::BASE_URL.'/api/v1/revendedor/organizacoes',
            $this->requisicoesApi()[0]->url(),
        );
        $this->assertSame(['Bearer token-revendedor'], $this->requisicoesApi()[0]->header('Authorization'));

        $tokens = $this->requisicoesToken();
        $this->assertCount(1, $tokens);
        $this->assertSame(self::CLIENT_ID, $tokens[0]['client_id']);
        $this->assertSame(self::CLIENT_SECRET, $tokens[0]['client_secret']);
    }

    public function test_2xx_com_json_invalido_vira_protocolo(): void
    {
        $this->fakeHttp(fn () => Http::response(
            '<html>não é json</html>',
            200,
            ['Content-Type' => 'text/html'],
        ));

        try {
            $this->clienteReal()->enviar(
                NotaFlowsPrincipal::revendedor(),
                'GET',
                '/v1/revendedor/organizacoes',
            );
            $this->fail('Esperava NotaFlowsProtocoloException.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_invalida', $e->codigo());
            $this->assertFalse($e->ehTransitoria());
        }

        $this->assertCount(1, $this->requisicoesApi());
    }
}
