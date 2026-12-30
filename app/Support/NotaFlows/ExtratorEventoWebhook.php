<?php

namespace App\Support\NotaFlows;

use Illuminate\Support\Str;

/**
 * Extrator tolerante do envelope do webhook (T6.4, D5, premissa P1).
 *
 * O corpo é só gatilho: aqui se extrai `evento`, `referencia` (UUID) e
 * `dados.valido_ate`; o estado sempre vem do `GET /v1/nfce/{referencia}`.
 */
final class ExtratorEventoWebhook
{
    /**
     * @param  array<string, mixed>  $corpo
     * @return array{evento: ?string, referencia: ?string, valido_ate: ?string}
     */
    public static function extrair(array $corpo): array
    {
        return [
            'evento' => self::evento($corpo),
            'referencia' => self::referencia($corpo),
            'valido_ate' => self::validoAte($corpo),
        ];
    }

    /**
     * @param  array<string, mixed>  $corpo
     */
    private static function evento(array $corpo): ?string
    {
        foreach (['evento', 'tipo', 'event'] as $campo) {
            if (! array_key_exists($campo, $corpo)) {
                continue;
            }

            $valor = $corpo[$campo];

            if (! is_string($valor)) {
                return null;
            }

            return preg_match('/^[a-z_]+(\.[a-z_]+)?$/', $valor) === 1 ? $valor : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $corpo
     */
    private static function referencia(array $corpo): ?string
    {
        $candidatos = [];

        if (array_key_exists('referencia', $corpo)) {
            $candidatos[] = $corpo['referencia'];
        }

        $dados = $corpo['dados'] ?? null;

        if (is_array($dados) && array_key_exists('referencia', $dados)) {
            $candidatos[] = $dados['referencia'];
        }

        foreach ($candidatos as $candidato) {
            if ($candidato === null) {
                continue;
            }

            if (is_string($candidato) && Str::isUuid($candidato)) {
                return $candidato;
            }

            return null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $corpo
     */
    private static function validoAte(array $corpo): ?string
    {
        $dados = $corpo['dados'] ?? null;

        if (! is_array($dados)) {
            return null;
        }

        $valor = $dados['valido_ate'] ?? null;

        if (! is_string($valor) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) !== 1) {
            return null;
        }

        [$ano, $mes, $dia] = array_map('intval', explode('-', $valor));

        return checkdate($mes, $dia, $ano) ? $valor : null;
    }
}
