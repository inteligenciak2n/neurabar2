<?php

namespace Tests\Feature\NotaFlows;

use App\Exceptions\NotaFlows\CancelamentoNfceNaoPermitidaException;
use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Allow-list fechada de códigos do cancelamento (T7.3, D9).
 *
 * Referência do plano: CancelamentoNfceNaoPermitidaExceptionTest.
 */
class CancelamentoNfceNaoPermitidaExceptionTest extends TestCase
{
    public function test_codigo_fora_da_lista_lanca(): void
    {
        $esperados = [
            'nota_nao_cancelavel',
            'nota_ja_cancelada',
            'cancelamento_em_andamento',
            'cancelamento_recusado',
            'provedor_indisponivel',
            'vinculo_indisponivel',
            'acesso_negado',
            'revendedor_suspenso',
            'revendedor_encerrado',
            'vinculo_sem_escopo',
        ];

        $this->assertSame($esperados, CancelamentoNfceNaoPermitidaException::CODIGOS);

        foreach (CancelamentoNfceNaoPermitidaException::CODIGOS as $codigo) {
            $excecao = new CancelamentoNfceNaoPermitidaException($codigo);

            $this->assertSame($codigo, $excecao->codigo());
            $this->assertContains($codigo, NotaFlowsMensagensEmissao::CODIGOS);
            $this->assertNotSame('', trim($excecao->getMessage()));
            $this->assertNotSame(NotaFlowsMensagensEmissao::MENSAGEM_GENERICA, $excecao->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);

        new CancelamentoNfceNaoPermitidaException('codigo_que_nao_existe');
    }
}
