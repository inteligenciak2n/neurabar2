<?php

namespace App\Support\NotaFlows;

/**
 * Classificação defensiva dos motivos de gate de produção (T10.8, D7/D8).
 *
 * O formato de `motivo` não é contratual: procura apenas os tokens exatos,
 * de forma case-insensitive; o texto original do provedor continua sendo
 * exibido em `motivo_provedor`.
 */
final class MotivoGateProducao
{
    /**
     * @var list<array{codigo: string, tipo: string, mensagem: string}>
     */
    private const GATES = [
        [
            'codigo' => 'producao_desabilitada',
            'tipo' => 'plataforma',
            'mensagem' => 'Production issuance is not enabled on the fiscal platform yet.',
        ],
        [
            'codigo' => 'certificado_nao_testado',
            'tipo' => 'venue',
            'mensagem' => 'Test the certificate in Settings > Fiscal before issuing in production.',
        ],
        [
            'codigo' => 'csrt_nao_configurado',
            'tipo' => 'plataforma',
            'mensagem' => 'The platform has no production CSRT configured for this state.',
        ],
        [
            'codigo' => 'municipio_nfse_nao_habilitado',
            'tipo' => 'plataforma',
            'mensagem' => 'The municipality is not enabled in production on the fiscal platform.',
        ],
        [
            'codigo' => 'FalhaAntesDoEnvio',
            'tipo' => 'pre_envio',
            'mensagem' => 'The fiscal platform failed before sending to SEFAZ. Nothing was sent; try again.',
        ],
    ];

    /**
     * @return array{codigo: string, tipo: string, mensagem: string}|null
     */
    public static function classificar(?string $motivoProvedor): ?array
    {
        if ($motivoProvedor === null || trim($motivoProvedor) === '') {
            return null;
        }

        foreach (self::GATES as $gate) {
            if (stripos($motivoProvedor, $gate['codigo']) !== false) {
                return $gate;
            }
        }

        return null;
    }
}
