<?php

namespace Tests\Unit\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * O driver real e o fake delegam ao mesmo NotaFlowsValidadorRequisicao.
 *
 * Referência do plano: NotaFlowsValidadorRequisicaoTest::test_real_e_fake_usam_o_mesmo_validador.
 */
class NotaFlowsValidadorRequisicaoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

        config([
            'notaflows.driver' => null,
            'notaflows.base_url' => 'https://api.nota-flows.com',
            'notaflows.token_url' => 'https://api.nota-flows.com/oauth/token',
            'notaflows.client_id' => 'cliente-teste',
            'notaflows.client_secret' => 'segredo-teste',
            'notaflows.cache_store' => 'array',
        ]);
    }

    public function test_real_e_fake_usam_o_mesmo_validador(): void
    {
        Http::fake();

        $fake = $this->app->make(NotaFlowsContract::class);
        $this->assertInstanceOf(FakeNotaFlowsClient::class, $fake);

        config(['notaflows.driver' => 'real']);
        $real = $this->app->make(NotaFlowsContract::class);
        $this->assertInstanceOf(NotaFlowsClient::class, $real);

        $casos = [
            ['POST', '/v1/emitentes', ['x' => 1], null, [], 'chave_idempotencia_ausente'],
            ['POST', '/v1/webhooks', [], 'abc', [], 'chave_idempotencia_invalida'],
            ['GET', '/v2/x', [], null, [], 'requisicao_invalida'],
            ['POST', '/v1/webhooks', ['url' => 'https://x'], 'chave-valida-123', [['name' => 'arquivo', 'contents' => 'x']], 'requisicao_invalida'],
        ];

        $principal = NotaFlowsPrincipal::revendedor();

        foreach ($casos as [$metodo, $caminho, $corpo, $chave, $multipart, $codigoEsperado]) {
            foreach ([$real, $fake] as $cliente) {
                try {
                    $cliente->enviar($principal, $metodo, $caminho, $corpo, $chave, [], $multipart);
                    $this->fail('Esperava NotaFlowsRequisicaoInvalidaException.');
                } catch (NotaFlowsRequisicaoInvalidaException $e) {
                    $this->assertSame($codigoEsperado, $e->codigo());
                    $this->assertSame($e->codigo(), $e->codigo());
                }
            }
        }

        Http::assertNothingSent();
    }
}
