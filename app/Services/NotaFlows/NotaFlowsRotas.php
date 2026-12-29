<?php

namespace App\Services\NotaFlows;

/**
 * Rotas da NotaFlows 2.0.0 que exigem `Idempotency-Key` (D7).
 *
 * Os placeholders `{ref}` representam um segmento de caminho. A lista é
 * conferida contra o contrato pinado por NotaFlowsContratoPinadoTest.
 */
final class NotaFlowsRotas
{
    /**
     * @var list<string>
     */
    public const EXIGEM_CHAVE_IDEMPOTENCIA = [
        '/v1/certificados',
        '/v1/certificados/{ref}/substituir',
        '/v1/emitentes',
        '/v1/emitentes/{ref}/series',
        '/v1/clientes',
        '/v1/produtos',
        '/v1/webhooks',
        '/v1/organizacoes',
        '/v1/organizacoes/{ref}/credenciais',
        '/v1/organizacoes/{ref}/credenciais/{ref}/rotacao',
        '/v1/transferencias',
        '/v1/nfce',
        '/v1/nfce/{ref}/cancelamento',
    ];

    public static function exigeChaveIdempotencia(string $metodo, string $caminho): bool
    {
        if (strtoupper($metodo) !== 'POST') {
            return false;
        }

        $caminho = rtrim($caminho, '/');

        foreach (self::EXIGEM_CHAVE_IDEMPOTENCIA as $padrao) {
            $partes = preg_split('/\{[^}]+\}/', $padrao) ?: [];
            $regex = '#^'.implode(
                '[^/]+',
                array_map(static fn (string $parte): string => preg_quote($parte, '#'), $partes),
            ).'$#';

            if (preg_match($regex, $caminho) === 1) {
                return true;
            }
        }

        return false;
    }
}
