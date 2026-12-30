<?php

namespace Tests\Unit\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsAcessoNegadoException;
use App\Exceptions\NotaFlows\NotaFlowsAutenticacaoException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsException;
use App\Exceptions\NotaFlows\NotaFlowsLimiteException;
use App\Exceptions\NotaFlows\NotaFlowsNaoEncontradoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use App\Services\NotaFlows\NotaFlowsProblema;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Mapeamento de respostas de erro do provedor (application/problem+json).
 *
 * Referência do plano: Tests\Unit\NotaFlows\NotaFlowsProblemaTest.
 */
class NotaFlowsProblemaTest extends TestCase
{
    /**
     * @param  array<string, mixed>|string  $corpo
     * @param  array<string, string>  $headers
     */
    private function problema(int $status, array|string $corpo, array $headers = []): NotaFlowsException
    {
        Http::preventStrayRequests();

        if (is_array($corpo)) {
            $headers = array_merge(['Content-Type' => 'application/problem+json'], $headers);
        }

        $url = 'https://api.nota-flows.com/exemplo/'.bin2hex(random_bytes(4));

        Http::fake([
            $url => Http::response($corpo, $status, $headers),
        ]);

        $response = Http::get($url);

        $excecao = NotaFlowsProblema::deResposta($response);
        $this->assertInstanceOf(NotaFlowsException::class, $excecao);

        return $excecao;
    }

    public function test_400_vira_validacao(): void
    {
        $e = $this->problema(400, [
            'tipo' => 'https://api.nota-flows.com/problemas/dados_invalidos',
            'titulo' => 'Dados inválidos',
            'status' => 400,
            'codigo' => 'dados_invalidos',
        ]);

        $this->assertInstanceOf(NotaFlowsValidacaoException::class, $e);
        $this->assertSame(400, $e->status());
        $this->assertSame('dados_invalidos', $e->codigo());
        $this->assertFalse($e->ehTransitoria());
    }

    public function test_401_vira_autenticacao_com_codigo_nao_autenticado(): void
    {
        $e = $this->problema(401, [
            'titulo' => 'Não autenticado',
            'status' => 401,
        ]);

        $this->assertInstanceOf(NotaFlowsAutenticacaoException::class, $e);
        $this->assertSame(401, $e->status());
        $this->assertSame('nao_autenticado', $e->codigo());
        $this->assertFalse($e->ehTransitoria());
    }

    public function test_403_preserva_codigo_do_provedor(): void
    {
        $e = $this->problema(403, [
            'titulo' => 'Revendedor suspenso',
            'status' => 403,
            'codigo' => 'revendedor_suspenso',
        ]);

        $this->assertInstanceOf(NotaFlowsAcessoNegadoException::class, $e);
        $this->assertSame(403, $e->status());
        $this->assertSame('revendedor_suspenso', $e->codigo());
        $this->assertFalse($e->ehTransitoria());
    }

    public function test_404_vira_nao_encontrado(): void
    {
        $e = $this->problema(404, [
            'titulo' => 'Não encontrado',
            'status' => 404,
            'codigo' => 'emitente_nao_encontrado',
        ]);

        $this->assertInstanceOf(NotaFlowsNaoEncontradoException::class, $e);
        $this->assertSame(404, $e->status());
        $this->assertSame('emitente_nao_encontrado', $e->codigo());
        $this->assertFalse($e->ehTransitoria());
    }

    public function test_409_operacao_em_andamento_e_transitoria(): void
    {
        $e = $this->problema(409, [
            'titulo' => 'Operação em andamento',
            'status' => 409,
            'codigo' => 'operacao_em_andamento',
        ], ['Retry-After' => '1']);

        $this->assertInstanceOf(NotaFlowsConflitoException::class, $e);
        $this->assertSame(409, $e->status());
        $this->assertSame('operacao_em_andamento', $e->codigo());
        $this->assertTrue($e->ehTransitoria());
        $this->assertSame(1, $e->retryAfter());
    }

    public function test_409_conflito_de_negocio_nao_e_transitorio(): void
    {
        $e = $this->problema(409, [
            'titulo' => 'Chave reutilizada',
            'status' => 409,
            'codigo' => 'chave_idempotencia_reutilizada',
        ]);

        $this->assertInstanceOf(NotaFlowsConflitoException::class, $e);
        $this->assertSame('chave_idempotencia_reutilizada', $e->codigo());
        $this->assertFalse($e->ehTransitoria());
    }

    public function test_422_expoe_erros_por_campo(): void
    {
        $erros = [
            'cnpj' => ['CNPJ inválido.'],
            'serie' => ['Campo obrigatório.', 'Deve ser numérico.'],
        ];

        $e = $this->problema(422, [
            'titulo' => 'Falha de validação',
            'status' => 422,
            'codigo' => 'validacao',
            'erros' => $erros,
        ]);

        $this->assertInstanceOf(NotaFlowsValidacaoException::class, $e);
        $this->assertSame(422, $e->status());
        $this->assertSame('validacao', $e->codigo());
        $this->assertSame($erros, $e->erros());
    }

    public function test_429_vira_limite_com_retry_after(): void
    {
        $e = $this->problema(429, [
            'titulo' => 'Muitas requisições',
            'status' => 429,
        ], ['Retry-After' => '5']);

        $this->assertInstanceOf(NotaFlowsLimiteException::class, $e);
        $this->assertSame(429, $e->status());
        $this->assertSame('limite_requisicoes', $e->codigo());
        $this->assertTrue($e->ehTransitoria());
        $this->assertSame(5, $e->retryAfter());
    }

    public function test_429_preserva_codigo_do_provedor(): void
    {
        $e = $this->problema(429, [
            'titulo' => 'Limite',
            'status' => 429,
            'codigo' => 'limite_orgao_publico',
        ]);

        $this->assertInstanceOf(NotaFlowsLimiteException::class, $e);
        $this->assertSame('limite_orgao_publico', $e->codigo());
    }

    public function test_500_nao_e_transitoria(): void
    {
        $e = $this->problema(500, [
            'titulo' => 'Erro interno',
            'status' => 500,
            'codigo' => 'erro_interno',
        ]);

        $this->assertInstanceOf(NotaFlowsServidorException::class, $e);
        $this->assertSame(500, $e->status());
        $this->assertSame('erro_interno', $e->codigo());
        $this->assertFalse($e->ehTransitoria());
    }

    public function test_503_e_transitoria(): void
    {
        $e = $this->problema(503, [
            'titulo' => 'Indisponível',
            'status' => 503,
            'codigo' => 'servico_indisponivel',
        ]);

        $this->assertInstanceOf(NotaFlowsServidorException::class, $e);
        $this->assertSame(503, $e->status());
        $this->assertTrue($e->ehTransitoria());
    }

    public function test_502_e_504_sao_transitorias(): void
    {
        foreach ([502, 504] as $status) {
            $e = $this->problema($status, ['titulo' => 'Erro de gateway', 'status' => $status]);

            $this->assertInstanceOf(NotaFlowsServidorException::class, $e);
            $this->assertSame($status, $e->status());
            $this->assertTrue($e->ehTransitoria(), "status {$status} deveria ser transitório");
        }
    }

    public function test_outro_4xx_cai_na_excecao_base(): void
    {
        $e = $this->problema(418, [
            'titulo' => 'Sou um bule',
            'status' => 418,
            'codigo' => 'bule',
        ]);

        $this->assertSame(NotaFlowsException::class, $e::class);
        $this->assertSame(418, $e->status());
        $this->assertSame('bule', $e->codigo());
        $this->assertFalse($e->ehTransitoria());
    }

    public function test_corpo_nao_json_vira_resposta_invalida(): void
    {
        $html = $this->problema(500, '<html><body>Erro HTML do proxy</body></html>', [
            'Content-Type' => 'text/html',
        ]);

        $this->assertInstanceOf(NotaFlowsServidorException::class, $html);
        $this->assertSame(500, $html->status());
        $this->assertSame('resposta_invalida', $html->codigo());
        $this->assertNull($html->titulo());
        $this->assertNull($html->detalhe());
        $this->assertSame([], $html->erros());
        $this->assertStringNotContainsString('Erro HTML do proxy', $html->getMessage());

        $vazio = $this->problema(404, '', ['Content-Type' => 'application/problem+json']);

        $this->assertInstanceOf(NotaFlowsNaoEncontradoException::class, $vazio);
        $this->assertSame('resposta_invalida', $vazio->codigo());
    }

    public function test_retry_after_invalido_vira_nulo(): void
    {
        $e = $this->problema(429, [
            'titulo' => 'Muitas requisições',
            'status' => 429,
        ], ['Retry-After' => 'abc']);

        $this->assertInstanceOf(NotaFlowsLimiteException::class, $e);
        $this->assertNull($e->retryAfter());
    }

    public function test_detalhe_truncado_a_500_caracteres(): void
    {
        $detalhe = str_repeat('a', 600);

        $e = $this->problema(400, [
            'titulo' => 'Erro',
            'status' => 400,
            'codigo' => 'erro',
            'detalhe' => $detalhe,
        ]);

        $this->assertSame(500, mb_strlen((string) $e->detalhe()));
        $this->assertSame(str_repeat('a', 500), $e->detalhe());
    }

    public function test_campos_ausentes_viram_null_e_array_vazio(): void
    {
        $e = $this->problema(404, ['status' => 404]);

        $this->assertNull($e->titulo());
        $this->assertNull($e->detalhe());
        $this->assertSame([], $e->erros());
        $this->assertSame('resposta_invalida', $e->codigo());
        $this->assertNull($e->retryAfter());
    }

    public function test_mensagem_nao_contem_detalhe_bruto_do_corpo(): void
    {
        $e = $this->problema(422, [
            'titulo' => 'Falha de validação',
            'status' => 422,
            'codigo' => 'validacao',
            'detalhe' => 'DETALHE-SENSIVEL-XYZ com dados do cliente',
        ]);

        $this->assertInstanceOf(NotaFlowsValidacaoException::class, $e);
        $this->assertSame('NotaFlows 422 validacao: Falha de validação', $e->getMessage());
        $this->assertStringNotContainsString('DETALHE-SENSIVEL-XYZ', $e->getMessage());
        $this->assertSame('DETALHE-SENSIVEL-XYZ com dados do cliente', $e->detalhe());
    }
}
