<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsArquivo;
use App\Services\NotaFlows\NotaFlowsNotasApi;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Consulta autoritativa e download de XML/PDF de NFC-e (T6.1, D5, D6).
 *
 * Referência do plano: NotaFlowsNotasApiTest.
 */
class NotaFlowsNotasApiTest extends TestCase
{
    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'notaflows.driver' => null,
            'notaflows.cache_store' => 'array',
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.api_prefix' => '/api',
            'notaflows.client_id' => 'cliente-revendedor-teste',
            'notaflows.client_secret' => 'segredo-revendedor-teste',
            'notaflows.oauth_scope' => null,
            'notaflows.token_margem_segundos' => 60,
            'notaflows.retry_tentativas' => 1,
            'notaflows.documentos.max_bytes' => 5242880,
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function api(): NotaFlowsNotasApi
    {
        return $this->app->make(NotaFlowsNotasApi::class);
    }

    private function delegado(): NotaFlowsPrincipal
    {
        return NotaFlowsPrincipal::delegado(
            'cliente-delegado-1',
            'segredo-delegado-1',
            ['notas:consultar'],
        );
    }

    public function test_consultar_mapeia_campos(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => [
                'referencia' => $referencia,
                'estado' => 'autorizada',
                'ambiente' => 'homologacao',
                'chave_acesso' => str_repeat('1', 44),
                'numero' => 42,
                'protocolo' => '135240000000001',
                'codigo_status' => 100,
                'motivo' => 'Autorizado o uso da NF-e',
                'autorizada_em' => '2026-12-29T10:00:00-03:00',
                'cancelada_em' => null,
                'documentos' => ['xml' => true, 'pdf' => true],
            ],
        ]));

        $nota = $this->api()->consultar($this->delegado(), $referencia);

        $this->assertSame([
            'referencia' => $referencia,
            'estado' => 'autorizada',
            'ambiente' => 'homologacao',
            'chave_acesso' => str_repeat('1', 44),
            'numero' => 42,
            'protocolo' => '135240000000001',
            'codigo_status' => 100,
            'motivo' => 'Autorizado o uso da NF-e',
            'autorizada_em' => '2026-12-29T10:00:00-03:00',
            'cancelada_em' => null,
            'documento_xml' => true,
            'documento_pdf' => true,
        ], $nota);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('GET', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/nfce/'.$referencia, $requisicoes[0]['caminho']);
    }

    public function test_consultar_referencia_divergente(): void
    {
        $referencia = (string) Str::uuid();
        $outra = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => ['referencia' => $outra, 'estado' => 'autorizada'],
        ]));

        try {
            $this->api()->consultar($this->delegado(), $referencia);
            $this->fail('Esperava referencia_divergente.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('referencia_divergente', $e->codigo());
        }
    }

    public function test_consultar_sem_estado(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/nfce/'.$referencia, new NotaFlowsResposta(200, [
            'dados' => ['referencia' => $referencia],
        ]));

        try {
            $this->api()->consultar($this->delegado(), $referencia);
            $this->fail('Esperava resposta_sem_estado.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_sem_estado', $e->codigo());
        }
    }

    public function test_download_content_type_invalido(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responderArquivo(
            '/v1/nfce/'.$referencia.'/xml',
            new NotaFlowsArquivo('<html></html>', 'text/html'),
        );

        try {
            $this->api()->baixarXml($this->delegado(), $referencia);
            $this->fail('Esperava documento_resposta_invalida.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('documento_resposta_invalida', $e->codigo());
        }
    }

    public function test_download_acima_do_limite(): void
    {
        $referencia = (string) Str::uuid();

        config(['notaflows.documentos.max_bytes' => 10]);

        $this->fake->responderArquivo(
            '/v1/nfce/'.$referencia.'/pdf',
            new NotaFlowsArquivo(str_repeat('a', 11), 'application/pdf'),
        );

        try {
            $this->api()->baixarPdf($this->delegado(), $referencia);
            $this->fail('Esperava documento_resposta_invalida.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('documento_resposta_invalida', $e->codigo());
        }
    }

    public function test_baixar_xml_e_pdf_usam_caminhos_e_tipos_corretos(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responderArquivo(
            '/v1/nfce/'.$referencia.'/xml',
            new NotaFlowsArquivo('<xml/>', 'application/xml'),
        );
        $this->fake->responderArquivo(
            '/v1/nfce/'.$referencia.'/pdf',
            new NotaFlowsArquivo('%PDF-1.4', 'application/pdf'),
        );

        $xml = $this->api()->baixarXml($this->delegado(), $referencia);
        $pdf = $this->api()->baixarPdf($this->delegado(), $referencia);

        $this->assertSame('<xml/>', $xml->conteudo);
        $this->assertSame('application/xml', $xml->contentType);
        $this->assertSame('%PDF-1.4', $pdf->conteudo);
        $this->assertSame('application/pdf', $pdf->contentType);
    }

    public function test_exige_principal_delegado(): void
    {
        $referencia = (string) Str::uuid();

        foreach (['consultar', 'baixarXml', 'baixarPdf'] as $metodo) {
            try {
                $this->api()->{$metodo}(NotaFlowsPrincipal::revendedor(), $referencia);
                $this->fail('Esperava principal_invalido em '.$metodo);
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('principal_invalido', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }
}
