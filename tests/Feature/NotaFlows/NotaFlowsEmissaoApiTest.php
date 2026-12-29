<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsEmissaoApi;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Services\NotaFlows\NotaFlowsRotas;
use App\Services\NotaFlows\NotaFlowsValidadorRequisicao;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Serviço de emissão `POST /v1/nfce` (T5.4, D3, D10).
 *
 * Referência do plano: NotaFlowsEmissaoApiTest.
 */
class NotaFlowsEmissaoApiTest extends TestCase
{
    private FakeNotaFlowsClient $fake;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();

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
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function api(): NotaFlowsEmissaoApi
    {
        return $this->app->make(NotaFlowsEmissaoApi::class);
    }

    private function delegado(): NotaFlowsPrincipal
    {
        return NotaFlowsPrincipal::delegado(
            'cliente-delegado-1',
            'segredo-delegado-1',
            ['notas:emitir'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'emitente' => (string) Str::uuid(),
            'serie' => 1,
            'natureza_operacao' => 'VENDA',
            'itens' => [[
                'codigo' => 'P1',
                'descricao' => 'Produto',
                'ncm' => '21069090',
                'cfop' => '5102',
                'unidade' => 'UN',
                'quantidade' => '1.0000',
                'valor_unitario' => '10.0000',
                'desconto' => '0.00',
                'tributacao' => ['icms' => ['origem' => 0, 'csosn' => '102'], 'pis' => ['cst' => '49'], 'cofins' => ['cst' => '49']],
            ]],
            'pagamentos' => [['forma' => '01', 'valor' => '10.00']],
            'valor_total' => '10.00',
            'troco' => '0.00',
            'presenca' => 'presencial',
        ];
    }

    public function test_emite_nfce_com_chave_e_corpo(): void
    {
        $uuid = (string) Str::uuid();
        $payload = $this->payload();
        $chave = 'venue-1:attendance-1:1';

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(202, [
            'dados' => ['referencia' => $uuid, 'estado' => 'pendente', 'ambiente' => 'homologacao'],
        ]));

        $resultado = $this->api()->emitirNfce($this->delegado(), $chave, $payload);

        $this->assertSame([
            'referencia' => $uuid,
            'status' => 'pendente',
            'ambiente' => 'homologacao',
            'replay' => false,
        ], $resultado);

        $this->fake->afirmarEnviado('POST', '/v1/nfce');
        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/nfce', $requisicoes[0]['caminho']);
        $this->assertSame($payload, $requisicoes[0]['corpo']);
        $this->assertSame($chave, $requisicoes[0]['chaveIdempotencia']);
        $this->assertStringStartsWith('delegado:', $requisicoes[0]['principal']);
    }

    public function test_sem_chave_recusa_localmente(): void
    {
        $this->assertTrue(NotaFlowsRotas::exigeChaveIdempotencia('POST', '/v1/nfce'));

        try {
            NotaFlowsValidadorRequisicao::validar('POST', '/v1/nfce', [], null);
            $this->fail('Validador deveria recusar POST /v1/nfce sem chave.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('chave_idempotencia_ausente', $e->codigo());
        }

        try {
            $this->api()->emitirNfce($this->delegado(), '', $this->payload());
            $this->fail('API deveria recusar chave vazia localmente.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('chave_idempotencia_ausente', $e->codigo());
        }

        $this->assertCount(0, $this->fake->requisicoes());
    }

    public function test_replay_devolve_a_mesma_referencia(): void
    {
        $uuid = (string) Str::uuid();
        $payload = $this->payload();
        $chave = 'venue-1:attendance-1:1';

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(202, [
            'dados' => ['referencia' => $uuid, 'estado' => 'pendente', 'ambiente' => 'homologacao'],
        ]));

        $primeira = $this->api()->emitirNfce($this->delegado(), $chave, $payload);
        $replay = $this->api()->emitirNfce($this->delegado(), $chave, $payload);

        $this->assertFalse($primeira['replay']);
        $this->assertTrue($replay['replay']);
        $this->assertSame($uuid, $replay['referencia']);
        $this->assertCount(2, $this->fake->requisicoes());
        $this->assertSame($chave, $this->fake->requisicoes()[1]['chaveIdempotencia']);
    }

    public function test_mesma_chave_com_corpo_diferente_lanca_conflito(): void
    {
        $uuid = (string) Str::uuid();
        $payload = $this->payload();
        $chave = 'venue-1:attendance-1:1';

        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(202, [
            'dados' => ['referencia' => $uuid, 'estado' => 'pendente', 'ambiente' => 'homologacao'],
        ]));

        $this->api()->emitirNfce($this->delegado(), $chave, $payload);

        $this->expectException(NotaFlowsConflitoException::class);

        try {
            $this->api()->emitirNfce($this->delegado(), $chave, array_merge($payload, ['valor_total' => '11.00']));
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame('chave_idempotencia_reutilizada', $e->codigo());
            $this->assertSame(409, $e->status());

            throw $e;
        }
    }

    public function test_exige_principal_delegado(): void
    {
        $this->expectException(NotaFlowsRequisicaoInvalidaException::class);
        $this->expectExceptionMessageMatches('/principal_invalido/');

        try {
            $this->api()->emitirNfce(NotaFlowsPrincipal::revendedor(), 'venue-1:attendance-1:1', $this->payload());
        } finally {
            $this->assertCount(0, $this->fake->requisicoes());
        }
    }

    public function test_resposta_sem_referencia_lanca(): void
    {
        $this->fake->responder('POST', '/v1/nfce', new NotaFlowsResposta(202, [
            'dados' => ['estado' => 'pendente'],
        ]));

        $this->expectException(NotaFlowsProtocoloException::class);
        $this->expectExceptionMessageMatches('/resposta_sem_referencia/');

        try {
            $this->api()->emitirNfce($this->delegado(), 'venue-1:attendance-1:1', $this->payload());
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_sem_referencia', $e->codigo());

            throw $e;
        }
    }

    public function test_http_real_envia_authorization_e_idempotency_key(): void
    {
        $uuid = (string) Str::uuid();
        $payload = $this->payload();
        $chave = 'venue-1:attendance-1:1';

        Http::fake(function (Request $request) use ($uuid, $chave) {
            if ($request->url() === 'https://api.nota-flows.com/oauth/token') {
                return Http::response([
                    'access_token' => 'token-delegado-real',
                    'token_type' => 'Bearer',
                    'expires_in' => 900,
                ], 200);
            }

            $this->assertSame('https://api.nota-flows.com/api/v1/nfce', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame('Bearer token-delegado-real', $request->header('Authorization')[0] ?? null);
            $this->assertSame($chave, $request->header('Idempotency-Key')[0] ?? null);

            return Http::response([
                'dados' => ['referencia' => $uuid, 'estado' => 'pendente', 'ambiente' => 'homologacao'],
            ], 202);
        });

        $this->app->instance(NotaFlowsContract::class, $this->app->make(NotaFlowsClient::class));

        $resultado = $this->api()->emitirNfce($this->delegado(), $chave, $payload);

        $this->assertSame($uuid, $resultado['referencia']);
        $this->assertSame('pendente', $resultado['status']);
        $this->assertSame('homologacao', $resultado['ambiente']);
        $this->assertFalse($resultado['replay']);

        $enviadas = collect(Http::recorded())->filter(
            static fn (array $par): bool => $par[0]->url() === 'https://api.nota-flows.com/api/v1/nfce',
        );
        $this->assertCount(1, $enviadas);
        $this->assertSame($payload, $enviadas->first()[0]->data());
    }
}
