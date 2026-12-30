<?php

namespace Tests\Unit\NotaFlows;

use App\Support\NotaFlowsMensagensFiscais;
use Tests\TestCase;

/**
 * Mapeamento estável de códigos fiscais para mensagens em inglês (T3.8, D10).
 *
 * Referência do plano: NotaFlowsMensagensFiscaisTest.
 */
class NotaFlowsMensagensFiscaisTest extends TestCase
{
    public function test_todo_codigo_mapeado_tem_mensagem_em_ingles(): void
    {
        $this->assertNotEmpty(NotaFlowsMensagensFiscais::CODIGOS);

        foreach (NotaFlowsMensagensFiscais::CODIGOS as $codigo) {
            $mensagem = NotaFlowsMensagensFiscais::paraCodigo($codigo);

            $this->assertNotSame('', trim($mensagem), "Mensagem vazia para {$codigo}.");
            $this->assertNotSame(NotaFlowsMensagensFiscais::MENSAGEM_GENERICA, $mensagem, "Código {$codigo} sem mapeamento específico.");
            $this->assertDoesNotMatchRegularExpression('/[^\x20-\x7E]/', $mensagem, "Mensagem de {$codigo} não é ASCII/inglês simples.");
            $this->assertStringEndsWith('.', $mensagem, "Mensagem de {$codigo} sem ponto final.");
        }
    }

    public function test_d10_codes_estao_cobertos(): void
    {
        $obrigatorios = [
            'credencial_sem_permissao',
            'credencial_invalida',
            'provedor_indisponivel_para_o_venue',
            'provedor_indisponivel',
            'operacao_em_andamento',
            'fiscal_vinculo_nao_operacional',
            'validacao_falhou',
            'resposta_invalida',
        ];

        foreach ($obrigatorios as $codigo) {
            $this->assertContains($codigo, NotaFlowsMensagensFiscais::CODIGOS);
            $this->assertNotSame(NotaFlowsMensagensFiscais::MENSAGEM_GENERICA, NotaFlowsMensagensFiscais::paraCodigo($codigo));
        }

        $this->assertStringContainsString('support', strtolower(NotaFlowsMensagensFiscais::paraCodigo('fiscal_vinculo_nao_operacional')));
    }

    public function test_codigo_desconhecido_usa_mensagem_generica(): void
    {
        $this->assertSame(
            NotaFlowsMensagensFiscais::MENSAGEM_GENERICA,
            NotaFlowsMensagensFiscais::paraCodigo('codigo_que_nao_existe'),
        );
    }
}
