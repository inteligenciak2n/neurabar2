<?php

namespace Tests\Unit\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsProvisionamentoException;
use InvalidArgumentException;
use Tests\TestCase;

class NotaFlowsProvisionamentoExceptionTest extends TestCase
{
    public function test_codigos_novos_aceitos_e_desconhecido_rejeitado(): void
    {
        $codigosNovos = [
            'organizacao_em_transferencia',
            'organizacao_nao_resolvida',
            'email_dominio_do_representante',
            'transferencia_indisponivel',
        ];

        foreach ($codigosNovos as $codigo) {
            $excecao = new NotaFlowsProvisionamentoException('mensagem', $codigo);
            $this->assertSame($codigo, $excecao->codigo());
        }

        $this->expectException(InvalidArgumentException::class);

        new NotaFlowsProvisionamentoException('mensagem', 'codigo_inexistente');
    }
}
