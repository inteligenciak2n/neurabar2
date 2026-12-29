<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsProtocoloException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use App\Services\NotaFlows\NotaFlowsWebhooksApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Rotas /v1/webhooks sob credencial delegada (T6.1, D3).
 *
 * Referência do plano: NotaFlowsWebhooksApiTest.
 */
class NotaFlowsWebhooksApiTest extends TestCase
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
        ]);

        $this->fake = new FakeNotaFlowsClient;
        $this->app->instance(NotaFlowsContract::class, $this->fake);
    }

    private function api(): NotaFlowsWebhooksApi
    {
        return $this->app->make(NotaFlowsWebhooksApi::class);
    }

    private function delegado(): NotaFlowsPrincipal
    {
        return NotaFlowsPrincipal::delegado(
            'cliente-delegado-1',
            'segredo-delegado-1',
            ['webhooks:gerir'],
        );
    }

    public function test_criar_201_devolve_segredo_e_replay_nao(): void
    {
        $referencia = (string) Str::uuid();
        $segredo = 'SEGREDO-ASSINATURA-UMA-VEZ-XYZ';

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $referencia, 'url' => 'https://neurabar.test/api/notaflows/webhooks/vinculos/abc', 'estado' => 'ativo', 'eventos' => []],
            'segredo_assinatura' => $segredo,
        ]));

        $criado = $this->api()->criar(
            $this->delegado(),
            'neurabar:webhook:abc:1',
            'https://neurabar.test/api/notaflows/webhooks/vinculos/abc',
            config('notaflows.webhook.eventos'),
        );

        $this->assertSame($referencia, $criado['referencia']);
        $this->assertSame('ativo', $criado['estado']);
        $this->assertSame($segredo, $criado['segredo']);
        $this->assertFalse($criado['replay']);

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(
            200,
            ['dados' => ['referencia' => $referencia, 'url' => 'https://neurabar.test/api/notaflows/webhooks/vinculos/abc', 'estado' => 'ativo'], 'segredo_disponivel' => false],
            ['Idempotent-Replay' => 'true'],
        ));

        $replay = $this->api()->criar(
            $this->delegado(),
            'neurabar:webhook:abc:1',
            'https://neurabar.test/api/notaflows/webhooks/vinculos/abc',
            config('notaflows.webhook.eventos'),
        );

        $this->assertSame($referencia, $replay['referencia']);
        $this->assertNull($replay['segredo']);
        $this->assertTrue($replay['replay']);
    }

    public function test_criar_envia_url_e_eventos_na_ordem_da_config(): void
    {
        $referencia = (string) Str::uuid();
        $url = 'https://neurabar.test/api/notaflows/webhooks/vinculos/'.Str::uuid();

        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['referencia' => $referencia, 'estado' => 'ativo'],
            'segredo_assinatura' => 'SEGREDO-XYZ',
        ]));

        $eventos = config('notaflows.webhook.eventos');
        $this->api()->criar($this->delegado(), 'neurabar:webhook:abc:1', $url, $eventos);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame('/v1/webhooks', $requisicoes[0]['caminho']);
        $this->assertSame('neurabar:webhook:abc:1', $requisicoes[0]['chaveIdempotencia']);
        $this->assertSame(['url' => $url, 'eventos' => $eventos], $requisicoes[0]['corpo']);
        $this->assertSame([
            'nota.autorizada',
            'nota.rejeitada',
            'nota.denegada',
            'nota.cancelada',
            'nota.erro',
            'nota.em_contingencia',
            'certificado.vencendo',
        ], $requisicoes[0]['corpo']['eventos']);
    }

    public function test_criar_exige_chave(): void
    {
        try {
            $this->api()->criar($this->delegado(), '   ', 'https://neurabar.test/api/notaflows/webhooks/vinculos/abc', []);
            $this->fail('Esperava chave_idempotencia_ausente.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('chave_idempotencia_ausente', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_criar_resposta_sem_referencia(): void
    {
        $this->fake->responder('POST', '/v1/webhooks', new NotaFlowsResposta(201, [
            'dados' => ['estado' => 'ativo'],
            'segredo_assinatura' => 'SEGREDO-XYZ',
        ]));

        try {
            $this->api()->criar($this->delegado(), 'neurabar:webhook:abc:1', 'https://neurabar.test/api/notaflows/webhooks/vinculos/abc', []);
            $this->fail('Esperava resposta_sem_referencia.');
        } catch (NotaFlowsProtocoloException $e) {
            $this->assertSame('resposta_sem_referencia', $e->codigo());
        }
    }

    public function test_exige_principal_delegado(): void
    {
        $revendedor = NotaFlowsPrincipal::revendedor();

        foreach (['criar', 'listar'] as $metodo) {
            try {
                if ($metodo === 'criar') {
                    $this->api()->criar($revendedor, 'neurabar:webhook:abc:1', 'https://neurabar.test/api/notaflows/webhooks/vinculos/abc', []);
                } else {
                    $this->api()->listar($revendedor);
                }

                $this->fail('Esperava principal_invalido em '.$metodo);
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('principal_invalido', $e->codigo());
            }
        }

        try {
            $this->api()->desativar($revendedor, (string) Str::uuid());
            $this->fail('Esperava principal_invalido em desativar');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('principal_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_listar_mapeia_webhooks(): void
    {
        $referencia = (string) Str::uuid();

        $this->fake->responder('GET', '/v1/webhooks', new NotaFlowsResposta(200, [
            'dados' => [[
                'referencia' => $referencia,
                'url' => 'https://neurabar.test/api/notaflows/webhooks/vinculos/abc',
                'estado' => 'ativo',
                'eventos' => ['nota.autorizada'],
            ]],
        ]));

        $lista = $this->api()->listar($this->delegado());

        $this->assertSame([[
            'referencia' => $referencia,
            'url' => 'https://neurabar.test/api/notaflows/webhooks/vinculos/abc',
            'estado' => 'ativo',
        ]], $lista);

        $this->assertSame('GET', $this->fake->requisicoes()[0]['metodo']);
        $this->assertSame('/v1/webhooks', $this->fake->requisicoes()[0]['caminho']);
    }

    public function test_desativar_ignora_404_e_409_e_valida_referencia(): void
    {
        $referencia = (string) Str::uuid();
        $caminho = '/v1/webhooks/'.$referencia.'/desativar';

        $this->fake->responder('POST', $caminho, new NotaFlowsNaoEncontradoException(
            'NotaFlows 404 webhook_nao_encontrado.',
            404,
            'webhook_nao_encontrado',
        ));
        $this->api()->desativar($this->delegado(), $referencia);

        $this->fake->responder('POST', $caminho, new NotaFlowsConflitoException(
            'NotaFlows 409 webhook_ja_desativado.',
            409,
            'webhook_ja_desativado',
        ));
        $this->api()->desativar($this->delegado(), $referencia);

        try {
            $this->api()->desativar($this->delegado(), 'nao-e-uuid');
            $this->fail('Esperava requisicao_invalida.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('requisicao_invalida', $e->codigo());
        }
    }
}
