<?php

namespace Tests\Unit\NotaFlows;

use App\Support\NotaFlows\MotivoGateProducao;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Classificação defensiva dos motivos de gate de produção (T10.8, D7/D8).
 *
 * Referência do plano: MotivoGateProducaoTest.
 */
class MotivoGateProducaoTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function tokensProvider(): array
    {
        return [
            'producao_desabilitada' => [
                'Falha ao emitir: PRODUCAO_DESABILITADA na plataforma',
                'producao_desabilitada',
                'plataforma',
                'Production issuance is not enabled on the fiscal platform yet.',
            ],
            'certificado_nao_testado' => [
                'Erro: certificado_nao_testado (teste o certificado)',
                'certificado_nao_testado',
                'venue',
                'Test the certificate in Settings > Fiscal before issuing in production.',
            ],
            'csrt_nao_configurado' => [
                'Csrt_Nao_Configurado para a UF',
                'csrt_nao_configurado',
                'plataforma',
                'The platform has no production CSRT configured for this state.',
            ],
            'municipio_nfse_nao_habilitado' => [
                'municipio_nfse_nao_habilitado: 3550308',
                'municipio_nfse_nao_habilitado',
                'plataforma',
                'The municipality is not enabled in production on the fiscal platform.',
            ],
            'FalhaAntesDoEnvio' => [
                'falhaantesdoenvio - nada enviado',
                'FalhaAntesDoEnvio',
                'pre_envio',
                'The fiscal platform failed before sending to SEFAZ. Nothing was sent; try again.',
            ],
        ];
    }

    #[DataProvider('tokensProvider')]
    public function test_classifica_cada_gate(
        string $motivo,
        string $codigo,
        string $tipo,
        string $mensagem,
    ): void {
        $this->assertSame([
            'codigo' => $codigo,
            'tipo' => $tipo,
            'mensagem' => $mensagem,
        ], MotivoGateProducao::classificar($motivo));
    }

    public function test_vazio_retorna_null(): void
    {
        $this->assertNull(MotivoGateProducao::classificar(null));
        $this->assertNull(MotivoGateProducao::classificar(''));
        $this->assertNull(MotivoGateProducao::classificar('   '));
    }

    public function test_texto_livre_sem_token(): void
    {
        $this->assertNull(MotivoGateProducao::classificar('Rejeição SEFAZ 204: Duplicidade de NF-e'));
        $this->assertNull(MotivoGateProducao::classificar('Erro interno do provedor fiscal.'));
        $this->assertNull(MotivoGateProducao::classificar('producao com problema'));
    }

    public function test_precedencia(): void
    {
        $todos = 'producao_desabilitada certificado_nao_testado csrt_nao_configurado municipio_nfse_nao_habilitado FalhaAntesDoEnvio';
        $this->assertSame('producao_desabilitada', MotivoGateProducao::classificar($todos)['codigo']);

        $this->assertSame(
            'certificado_nao_testado',
            MotivoGateProducao::classificar('csrt_nao_configurado e certificado_nao_testado')['codigo'],
        );

        $this->assertSame(
            'csrt_nao_configurado',
            MotivoGateProducao::classificar('municipio_nfse_nao_habilitado + csrt_nao_configurado')['codigo'],
        );

        $this->assertSame(
            'municipio_nfse_nao_habilitado',
            MotivoGateProducao::classificar('FalhaAntesDoEnvio: municipio_nfse_nao_habilitado')['codigo'],
        );
    }
}
