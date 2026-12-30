<?php

namespace Tests\Unit\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsConfiguracaoFiscalException;
use App\Exceptions\NotaFlows\NotaFlowsConflitoException;
use App\Exceptions\NotaFlows\NotaFlowsServidorException;
use App\Exceptions\NotaFlows\NotaFlowsValidacaoException;
use Tests\TestCase;

/**
 * Mapeamento de erros do provedor para códigos estáveis da UI (T10.2, D6).
 *
 * Referência do plano: NotaFlowsConfiguracaoFiscalExceptionTest.
 */
class NotaFlowsConfiguracaoFiscalExceptionTest extends TestCase
{
    public function test_mapeia_sefaz_indisponivel(): void
    {
        $mapeada = NotaFlowsConfiguracaoFiscalException::deErroDoProvedor(new NotaFlowsServidorException(
            'NotaFlows 503 sefaz_indisponivel: SEFAZ indisponível.',
            503,
            'sefaz_indisponivel',
            'sefaz_indisponivel',
            'detalhe que não vaza',
            [],
            7,
        ));

        $this->assertInstanceOf(NotaFlowsConfiguracaoFiscalException::class, $mapeada);
        $this->assertSame('sefaz_indisponivel', $mapeada->codigo());
        $this->assertSame(503, $mapeada->status());
        $this->assertSame(7, $mapeada->retryAfter());
        $this->assertStringNotContainsString('detalhe que não vaza', $mapeada->getMessage());
    }

    public function test_mapeia_sefaz_resposta_ilegivel(): void
    {
        $mapeada = NotaFlowsConfiguracaoFiscalException::deErroDoProvedor(new NotaFlowsServidorException(
            'NotaFlows 502 sefaz_resposta_ilegivel: resposta ilegível.',
            502,
            'sefaz_resposta_ilegivel',
            'sefaz_resposta_ilegivel',
        ));

        $this->assertSame('sefaz_resposta_ilegivel', $mapeada->codigo());
        $this->assertSame(502, $mapeada->status());
    }

    public function test_mapeia_certificado_nao_ativo_409(): void
    {
        $mapeada = NotaFlowsConfiguracaoFiscalException::deErroDoProvedor(new NotaFlowsConflitoException(
            'NotaFlows 409 certificado_nao_ativo: certificado inativo.',
            409,
            'certificado_nao_ativo',
            'certificado_nao_ativo',
        ));

        $this->assertSame('certificado_nao_ativo', $mapeada->codigo());
        $this->assertSame(409, $mapeada->status());
    }

    public function test_mapeia_emitente_nao_encontrado(): void
    {
        $mapeada = NotaFlowsConfiguracaoFiscalException::deErroDoProvedor(new NotaFlowsValidacaoException(
            'NotaFlows 422 emitente_nao_encontrado: emitente ausente.',
            422,
            'emitente_nao_encontrado',
            'emitente_nao_encontrado',
        ));

        $this->assertSame('emitente_inconsistente', $mapeada->codigo());
        $this->assertSame(422, $mapeada->status());
    }

    public function test_5xx_generico_inalterado(): void
    {
        $mapeada = NotaFlowsConfiguracaoFiscalException::deErroDoProvedor(new NotaFlowsServidorException(
            'NotaFlows 500 erro_interno: falha.',
            500,
            'erro_interno',
            'erro_interno',
        ));

        $this->assertSame('provedor_indisponivel', $mapeada->codigo());
        $this->assertSame(500, $mapeada->status());
    }

    public function test_validacao_generica_segue_intacta(): void
    {
        $original = new NotaFlowsValidacaoException(
            'NotaFlows 422 validacao_falhou: campo inválido.',
            422,
            'validacao_falhou',
            'validacao_falhou',
            null,
            ['cnpj' => ['inválido']],
        );

        $this->assertSame($original, NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($original));
    }

    public function test_conflito_desconhecido_segue_cru(): void
    {
        $original = new NotaFlowsConflitoException(
            'NotaFlows 409 algo_mais: conflito.',
            409,
            'algo_mais',
            'algo_mais',
        );

        $this->assertSame($original, NotaFlowsConfiguracaoFiscalException::deErroDoProvedor($original));
    }
}
