<?php

namespace Tests\Unit\NotaFlows;

use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use Tests\TestCase;

/**
 * Mensagens estáveis dos códigos de documento do consumidor (T11.3, D4, D7).
 *
 * Referência do plano: NotaFlowsMensagensEmissaoTest.
 */
class NotaFlowsMensagensEmissaoTest extends TestCase
{
    public function test_codigos_de_documento_do_consumidor_tem_mensagem(): void
    {
        foreach (['documento_consumidor_invalido', 'documento_nao_editavel'] as $codigo) {
            $this->assertContains($codigo, NotaFlowsMensagensEmissao::CODIGOS);
            $this->assertNotSame(
                NotaFlowsMensagensEmissao::MENSAGEM_GENERICA,
                NotaFlowsMensagensEmissao::paraCodigo($codigo),
            );
        }

        $this->assertSame(
            'The customer tax id on this order is invalid. Correct it and reissue.',
            NotaFlowsMensagensEmissao::paraCodigo('documento_consumidor_invalido'),
        );
        $this->assertSame(
            'The customer tax id can only be changed on a rejected note.',
            NotaFlowsMensagensEmissao::paraCodigo('documento_nao_editavel'),
        );
    }
}
