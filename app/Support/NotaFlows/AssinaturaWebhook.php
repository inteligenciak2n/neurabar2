<?php

namespace App\Support\NotaFlows;

/**
 * Validação fail-closed da assinatura HMAC dos webhooks da NotaFlows (T6.4, D12).
 *
 * Formato: `t=<unix>,v1=<hex>[,v1=<hex>...]`; assinatura sobre `t.'.'.corpo`.
 * Qualquer defeito de formato devolve false, sem exceção.
 */
final class AssinaturaWebhook
{
    public static function verificar(
        string $cabecalho,
        string $corpo,
        string $segredo,
        int $agora,
        int $tolerancia,
    ): bool {
        if ($segredo === '' || trim($cabecalho) === '') {
            return false;
        }

        $timestamp = null;
        $assinaturas = [];

        foreach (explode(',', $cabecalho) as $parte) {
            $parte = trim($parte);

            if ($parte === '') {
                return false;
            }

            $posicao = strpos($parte, '=');

            if ($posicao === false) {
                return false;
            }

            $chave = trim(substr($parte, 0, $posicao));
            $valor = trim(substr($parte, $posicao + 1));

            if ($valor === '') {
                return false;
            }

            if ($chave === 't') {
                if ($timestamp !== null || preg_match('/^\d+$/', $valor) !== 1) {
                    return false;
                }

                $timestamp = (int) $valor;

                if ($timestamp <= 0) {
                    return false;
                }
            } elseif ($chave === 'v1') {
                if (preg_match('/^[0-9a-fA-F]{64}$/', $valor) !== 1) {
                    return false;
                }

                $assinaturas[] = strtolower($valor);
            } else {
                return false;
            }
        }

        if ($timestamp === null || $assinaturas === []) {
            return false;
        }

        if (abs($agora - $timestamp) > $tolerancia) {
            return false;
        }

        $esperado = hash_hmac('sha256', $timestamp.'.'.$corpo, $segredo);

        foreach ($assinaturas as $assinatura) {
            if (hash_equals($esperado, $assinatura)) {
                return true;
            }
        }

        return false;
    }
}
