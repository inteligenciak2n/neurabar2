<?php

namespace Tests\Feature\NotaFlows;

use App\Contracts\NotaFlows\NotaFlowsContract;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Services\NotaFlows\FakeNotaFlowsClient;
use App\Services\NotaFlows\NotaFlowsCancelamentoApi;
use App\Services\NotaFlows\NotaFlowsPrincipal;
use App\Services\NotaFlows\NotaFlowsResposta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cliente tipado `POST /v1/nfce/{ref}/cancelamento` (T7.1, D1, D2, D6).
 *
 * Referência do plano: NotaFlowsCancelamentoApiTest.
 */
class NotaFlowsCancelamentoApiTest extends TestCase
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

    private function api(): NotaFlowsCancelamentoApi
    {
        return $this->app->make(NotaFlowsCancelamentoApi::class);
    }

    private function delegado(): NotaFlowsPrincipal
    {
        return NotaFlowsPrincipal::delegado(
            'cliente-delegado-1',
            'segredo-delegado-1',
            ['notas:emitir'],
        );
    }

    private function chave(): string
    {
        return '11111111-1111-1111-1111-111111111111:22222222-2222-2222-2222-222222222222:cancel:1';
    }

    private function justificativa(): string
    {
        return 'Cancelamento solicitado pelo operador da loja';
    }

    private function caminho(string $referencia): string
    {
        return '/v1/nfce/'.$referencia.'/cancelamento';
    }

    public function test_envia_post_com_chave_e_corpo_minimo(): void
    {
        $referencia = (string) Str::uuid();
        $chave = $this->chave();

        $this->fake->responder('POST', $this->caminho($referencia), new NotaFlowsResposta(200, [
            'dados' => ['estado' => 'cancelada', 'segredo_qualquer' => 'nao-deve-ser-lido'],
        ]));

        $resultado = $this->api()->cancelar($this->delegado(), $referencia, '  '.$this->justificativa().'  ', $chave);

        $this->assertSame(['replay' => false], $resultado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame('POST', $requisicoes[0]['metodo']);
        $this->assertSame($this->caminho($referencia), $requisicoes[0]['caminho']);
        $this->assertSame(['justificativa' => $this->justificativa()], $requisicoes[0]['corpo']);
        $this->assertArrayNotHasKey('codigo_motivo', $requisicoes[0]['corpo']);
        $this->assertSame($chave, $requisicoes[0]['chaveIdempotencia']);
        $this->assertStringStartsWith('delegado:', $requisicoes[0]['principal']);
    }

    public function test_recusa_principal_revendedor_sem_http(): void
    {
        $referencia = (string) Str::uuid();

        try {
            $this->api()->cancelar(NotaFlowsPrincipal::revendedor(), $referencia, $this->justificativa(), $this->chave());
            $this->fail('Esperava principal_invalido.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('principal_invalido', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_recusa_referencia_invalida_sem_http(): void
    {
        try {
            $this->api()->cancelar($this->delegado(), 'nao-e-uuid', $this->justificativa(), $this->chave());
            $this->fail('Esperava requisicao_invalida.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('requisicao_invalida', $e->codigo());
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_recusa_justificativa_fora_do_contrato_sem_http(): void
    {
        $referencia = (string) Str::uuid();
        $invalidas = [
            str_repeat('a', 14),
            str_repeat('a', 256),
            'Justificativa valida com quebra'.chr(10).'de linha aqui',
            'Justificativa valida com retorno'.chr(13).' de carro',
            '               ',
        ];

        foreach ($invalidas as $indice => $justificativa) {
            try {
                $this->api()->cancelar($this->delegado(), $referencia, $justificativa, $this->chave());
                $this->fail('Esperava validacao_falhou no caso '.$indice);
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('validacao_falhou', $e->codigo());
                $this->assertStringNotContainsString('quebra', $e->getMessage());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_recusa_chave_invalida_sem_http(): void
    {
        $referencia = (string) Str::uuid();

        try {
            $this->api()->cancelar($this->delegado(), $referencia, $this->justificativa(), '');
            $this->fail('Esperava chave_idempotencia_ausente.');
        } catch (NotaFlowsRequisicaoInvalidaException $e) {
            $this->assertSame('chave_idempotencia_ausente', $e->codigo());
        }

        foreach (['curta', 'chave com espaco', 'chave:/invalida!', str_repeat('a', 129)] as $chave) {
            try {
                $this->api()->cancelar($this->delegado(), $referencia, $this->justificativa(), $chave);
                $this->fail('Esperava chave_idempotencia_invalida para '.$chave);
            } catch (NotaFlowsRequisicaoInvalidaException $e) {
                $this->assertSame('chave_idempotencia_invalida', $e->codigo());
            }
        }

        $this->assertSame([], $this->fake->requisicoes());
    }

    public function test_replay_200_e_sucesso(): void
    {
        $referencia = (string) Str::uuid();
        $chave = $this->chave();

        $this->fake->responder('POST', $this->caminho($referencia), new NotaFlowsResposta(200, [
            'dados' => ['estado' => 'cancelada'],
        ]));

        $primeira = $this->api()->cancelar($this->delegado(), $referencia, $this->justificativa(), $chave);
        $replay = $this->api()->cancelar($this->delegado(), $referencia, $this->justificativa(), $chave);

        $this->assertFalse($primeira['replay']);
        $this->assertTrue($replay['replay']);
        $this->assertCount(2, $this->fake->requisicoes());
        $this->assertSame($chave, $this->fake->requisicoes()[1]['chaveIdempotencia']);
    }

    public function test_erros_tipados_propagam(): void
    {
        $referencia = (string) Str::uuid();
        $caminho = $this->caminho($referencia);

        $this->fake->responder('POST', $caminho, new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou.',
            422,
            'validacao_falhou',
        ));

        try {
            $this->api()->cancelar($this->delegado(), $referencia, $this->justificativa(), $this->chave());
            $this->fail('Esperava NotaFlowsValidacaoException.');
        } catch (NotaFlowsValidacaoException $e) {
            $this->assertSame('validacao_falhou', $e->codigo());
            $this->assertSame(422, $e->status());
        }

        $this->fake->responder('POST', $caminho, new NotaFlowsConflitoException(
            'NotaFlows 409 operacao_em_andamento.',
            409,
            'operacao_em_andamento',
        ));

        try {
            $this->api()->cancelar($this->delegado(), $referencia, $this->justificativa(), $this->chave());
            $this->fail('Esperava NotaFlowsConflitoException.');
        } catch (NotaFlowsConflitoException $e) {
            $this->assertSame('operacao_em_andamento', $e->codigo());
            $this->assertSame(409, $e->status());
        }
    }
}
