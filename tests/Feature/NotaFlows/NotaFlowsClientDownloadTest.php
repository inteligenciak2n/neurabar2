<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Download binário no cliente real: redirects https sem vazar Authorization (T6.1, D6).
 *
 * Referência do plano: NotaFlowsClientDownloadTest.
 */
class NotaFlowsClientDownloadTest extends TestCase
{
    private const BASE_URL = 'https://api.nota-flows.com';

    private const TOKEN_URL = 'https://api.nota-flows.com/oauth/token';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        config([
            'notaflows.driver' => 'real',
            'notaflows.base_url' => self::BASE_URL,
            'notaflows.token_url' => self::TOKEN_URL,
            'notaflows.api_prefix' => '/api',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.cache_store' => 'array',
            'notaflows.timeout_segundos' => 30,
            'notaflows.connect_timeout_segundos' => 5,
            'notaflows.retry_tentativas' => 1,
            'notaflows.token_margem_segundos' => 60,
            'notaflows.documentos.max_redirects' => 2,
            'notaflows.documentos.max_bytes' => 5242880,
        ]);
    }

    private function clienteReal(): NotaFlowsContract
    {
        return $this->app->make(NotaFlowsContract::class);
    }

    private function delegado(): NotaFlowsPrincipal
    {
        return NotaFlowsPrincipal::delegado('cliente-delegado-1', 'segredo-delegado-1', ['notas:consultar']);
    }

    /**
     * @param  callable(Request): mixed  $api
     */
    private function fakeHttp(callable $api): void
    {
        Http::fake(function (Request $request) use ($api) {
            if ($request->url() === self::TOKEN_URL) {
                return Http::response([
                    'access_token' => 'token-delegado',
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            }

            return $api($request);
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

            if ($request->url() !== self::TOKEN_URL) {
                $requisicoes[] = $request;
            }
        }

        return $requisicoes;
    }

    public function test_redirect_para_outro_host_nao_reenvia_authorization(): void
    {
        $referencia = (string) Str::uuid();
        $urlAssinada = 'https://storage.exemplo.com/documentos/xml?assinatura=segredo-url-assinada';

        $this->fakeHttp(function (Request $request) use ($referencia, $urlAssinada) {
            if ($request->url() === self::BASE_URL.'/api/v1/nfce/'.$referencia.'/xml') {
                return Http::response('', 302, ['Location' => $urlAssinada]);
            }

            if ($request->url() === $urlAssinada) {
                return Http::response('<xml/>', 200, ['Content-Type' => 'application/xml']);
            }

            $this->fail('URL inesperada: '.$request->url());
        });

        $arquivo = $this->clienteReal()->baixar(
            $this->delegado(),
            '/v1/nfce/'.$referencia.'/xml',
            ['application/xml', 'text/xml'],
            5242880,
        );

        $this->assertSame('<xml/>', $arquivo->conteudo);
        $this->assertSame('application/xml', $arquivo->contentType);

        $requisicoes = $this->requisicoesApi();
        $this->assertCount(2, $requisicoes);
        $this->assertSame('Bearer token-delegado', $requisicoes[0]->header('Authorization')[0] ?? null);
        $this->assertSame([], $requisicoes[1]->header('Authorization'));
        $this->assertStringNotContainsString('token-delegado', $requisicoes[1]->body());
    }

    public function test_redirect_http_e_recusado(): void
    {
        $referencia = (string) Str::uuid();

        $this->fakeHttp(function (Request $request) use ($referencia) {
            if ($request->url() === self::BASE_URL.'/api/v1/nfce/'.$referencia.'/xml') {
                return Http::response('', 302, ['Location' => 'http://inseguro.exemplo.com/xml']);
            }

            $this->fail('Não deveria seguir redirect http: '.$request->url());
        });

        try {
            $this->clienteReal()->baixar(
                $this->delegado(),
                '/v1/nfce/'.$referencia.'/xml',
                ['application/xml', 'text/xml'],
                5242880,
            );
            $this->fail('Esperava NotaFlowsProtocoloException para redirect http.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('documento_resposta_invalida', $e->codigo());
        }
    }

    public function test_download_200_devolve_arquivo_e_valida_content_type(): void
    {
        $referencia = (string) Str::uuid();
        $contentType = 'application/pdf; charset=binary';
        $corpo = '%PDF-1.4';

        $this->fakeHttp(function (Request $request) use ($referencia, &$contentType, &$corpo) {
            if ($request->url() === self::BASE_URL.'/api/v1/nfce/'.$referencia.'/pdf') {
                return Http::response($corpo, 200, ['Content-Type' => $contentType]);
            }

            $this->fail('URL inesperada: '.$request->url());
        });

        $arquivo = $this->clienteReal()->baixar(
            $this->delegado(),
            '/v1/nfce/'.$referencia.'/pdf',
            ['application/pdf'],
            5242880,
        );

        $this->assertSame('%PDF-1.4', $arquivo->conteudo);
        $this->assertSame('application/pdf', $arquivo->contentType);

        $contentType = 'text/html';
        $corpo = '<html/>';

        try {
            $this->clienteReal()->baixar(
                $this->delegado(),
                '/v1/nfce/'.$referencia.'/pdf',
                ['application/pdf'],
                5242880,
            );
            $this->fail('Esperava documento_resposta_invalida.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('documento_resposta_invalida', $e->codigo());
        }
    }

    public function test_download_acima_do_limite_falha(): void
    {
        $referencia = (string) Str::uuid();

        $this->fakeHttp(function (Request $request) use ($referencia) {
            if ($request->url() === self::BASE_URL.'/api/v1/nfce/'.$referencia.'/xml') {
                return Http::response(str_repeat('x', 20), 200, ['Content-Type' => 'application/xml']);
            }

            $this->fail('URL inesperada: '.$request->url());
        });

        try {
            $this->clienteReal()->baixar(
                $this->delegado(),
                '/v1/nfce/'.$referencia.'/xml',
                ['application/xml', 'text/xml'],
                10,
            );
            $this->fail('Esperava documento_resposta_invalida.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('documento_resposta_invalida', $e->codigo());
        }
    }
}
