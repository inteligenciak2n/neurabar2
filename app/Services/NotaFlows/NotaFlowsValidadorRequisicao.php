<?php

namespace App\Services\NotaFlows;

use App\Exceptions\NotaFlows\NotaFlowsRequisicaoInvalidaException;

/**
 * Validação local (fail-closed, antes de qualquer I/O) compartilhada pelo
 * driver real e pelo fake: caminho, corpo×multipart e Idempotency-Key (D7).
 */
final class NotaFlowsValidadorRequisicao
{
    public const FORMATO_CHAVE_IDEMPOTENCIA = '/^[A-Za-z0-9._:-]{8,128}$/';

    /**
     * @param  array<string, mixed>  $corpo
     * @param  array<int, array<string, mixed>>  $multipart
     */
    public static function validar(
        string $metodo,
        string $caminho,
        array $corpo = [],
        ?string $chaveIdempotencia = null,
        array $multipart = [],
    ): void {
        if (! self::caminhoValido($caminho)) {
            throw self::invalida(
                'requisicao_invalida',
                'caminho inválido: use um caminho /v1/... sem "..", "://", query ou fragmento.',
            );
        }

        if ($corpo !== [] && $multipart !== []) {
            throw self::invalida('requisicao_invalida', 'corpo e multipart são mutuamente exclusivos.');
        }

        if ($chaveIdempotencia !== null) {
            if (preg_match(self::FORMATO_CHAVE_IDEMPOTENCIA, $chaveIdempotencia) !== 1) {
                throw self::invalida(
                    'chave_idempotencia_invalida',
                    'Idempotency-Key fora do formato ^[A-Za-z0-9._:-]{8,128}$.',
                );
            }
        } elseif (NotaFlowsRotas::exigeChaveIdempotencia($metodo, $caminho)) {
            throw self::invalida(
                'chave_idempotencia_ausente',
                'a rota exige Idempotency-Key (obrigatória desde a NotaFlows 2.0.0).',
            );
        }
    }

    private static function caminhoValido(string $caminho): bool
    {
        if (! str_starts_with($caminho, '/v1/')) {
            return false;
        }

        if (str_contains($caminho, '..') || str_contains($caminho, '://')) {
            return false;
        }

        if (str_contains($caminho, '?') || str_contains($caminho, '#')) {
            return false;
        }

        return preg_match('/\s/', $caminho) !== 1;
    }

    private static function invalida(string $codigo, string $motivo): NotaFlowsRequisicaoInvalidaException
    {
        return new NotaFlowsRequisicaoInvalidaException(
            sprintf('NotaFlows %s: %s', $codigo, $motivo),
            null,
            $codigo,
            $codigo,
        );
    }
}
