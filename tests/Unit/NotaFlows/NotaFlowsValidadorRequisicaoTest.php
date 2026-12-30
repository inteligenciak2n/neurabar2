<?php

namespace Tests\Unit\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Services\NotaFlows\NotaFlowsValidadorRequisicao;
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

    public function test_rotas_de_provisionamento_exigem_chave(): void
    {
        $uuid = '11111111-1111-4111-8111-111111111111';
        $clientId = '22222222-2222-4222-8222-222222222222';

        $rotas = [
            '/v1/organizacoes',
            "/v1/organizacoes/{$uuid}/credenciais",
            "/v1/organizacoes/{$uuid}/credenciais/{$clientId}/rotacao",
        ];

        $principal = NotaFlowsPrincipal::revendedor();
        $fake = $this->app->make(NotaFlowsContract::class);
        $this->assertInstanceOf(FakeNotaFlowsClient::class, $fake);

        foreach ($rotas as $rota) {
            try {
                NotaFlowsValidadorRequisicao::validar('POST', $rota, ['x' => 1], null);
                $this->fail("Validador aceitou {$rota} sem chave.");
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('chave_idempotencia_ausente', $e->codigo());
            }

            try {
                $fake->enviar($principal, 'POST', $rota, ['x' => 1]);
                $this->fail("Fake aceitou {$rota} sem chave.");
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('chave_idempotencia_ausente', $e->codigo());
            }
        }

        $this->assertSame([], $fake->requisicoes());

        foreach ($rotas as $rota) {
            $fake->responder('POST', $rota, new NotaFlowsResposta(200, ['dados' => []]));

            $resposta = $fake->enviar($principal, 'POST', $rota, ['x' => 1], 'chave-valida-123');

            $this->assertSame(200, $resposta->status());
        }

        $recebidas = $fake->requisicoes();
        $this->assertCount(3, $recebidas);

        foreach ($recebidas as $indice => $requisicao) {
            $this->assertSame($rotas[$indice], $requisicao['caminho']);
            $this->assertSame('chave-valida-123', $requisicao['chaveIdempotencia']);
        }
    }

    public function test_transferencias_exige_chave(): void
    {
        $principal = NotaFlowsPrincipal::revendedor();
        $fake = $this->app->make(NotaFlowsContract::class);
        $this->assertInstanceOf(FakeNotaFlowsClient::class, $fake);

        try {
            NotaFlowsValidadorRequisicao::validar('POST', '/v1/transferencias', ['x' => 1], null);
            $this->fail('Validador aceitou POST /v1/transferencias sem chave.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('chave_idempotencia_ausente', $e->codigo());
        }

        try {
            $fake->enviar($principal, 'POST', '/v1/transferencias', ['x' => 1]);
            $this->fail('Fake aceitou POST /v1/transferencias sem chave.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('chave_idempotencia_ausente', $e->codigo());
        }

        $this->assertSame([], $fake->requisicoes());

        $uuid = '11111111-1111-4111-8111-111111111111';
        $caminhoGet = '/v1/transferencias/'.$uuid;
        $fake->responder('GET', $caminhoGet, new NotaFlowsResposta(200, ['dados' => ['uuid' => $uuid, 'estado' => 'solicitada']]));
        $respostaGet = $fake->enviar($principal, 'GET', $caminhoGet);
        $this->assertSame(200, $respostaGet->status());

        $fake->responder('POST', '/v1/transferencias', new NotaFlowsResposta(202, ['dados' => ['uuid' => $uuid, 'estado' => 'solicitada']]));
        $respostaPost = $fake->enviar($principal, 'POST', '/v1/transferencias', ['x' => 1], 'chave-valida-123');
        $this->assertSame(202, $respostaPost->status());

        $recebidas = $fake->requisicoes();
        $this->assertCount(2, $recebidas);
        $this->assertSame($caminhoGet, $recebidas[0]['caminho']);
        $this->assertNull($recebidas[0]['chaveIdempotencia']);
        $this->assertSame('/v1/transferencias', $recebidas[1]['caminho']);
        $this->assertSame('chave-valida-123', $recebidas[1]['chaveIdempotencia']);

        Http::assertNothingSent();
    }
}
