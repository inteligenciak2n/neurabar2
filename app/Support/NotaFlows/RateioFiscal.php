<?php

namespace App\Support\NotaFlows;

use InvalidArgumentException;

/**
 * Cálculo monetário em centavos inteiros (D6, T5.2).
 *
 * Nunca usa float/round: entradas são strings decimais do banco e o resultado
 * é sempre inteiro em centavos ou string formatada por divisão inteira.
 */
final class RateioFiscal
{
    /**
     * Converte uma string decimal em reais para centavos inteiros.
     * Aceita até 2 casas significativas (ex.: "12.5000" -> 1250).
     */
    public static function centavosDe(string $valor): int
    {
        $normalizado = trim($valor);

        if ($normalizado === '') {
            return 0;
        }

        if (preg_match('/^-?\d+(\.\d+)?$/', $normalizado) !== 1) {
            throw new InvalidArgumentException('Valor monetário inválido.');
        }

        $negativo = str_starts_with($normalizado, '-');

        if ($negativo) {
            $normalizado = substr($normalizado, 1);
        }

        [$inteiro, $frac] = array_pad(explode('.', $normalizado, 2), 2, '');
        $frac = str_pad($frac, 4, '0');

        if (strlen($frac) > 4) {
            $restoExtra = substr($frac, 4);
            $frac = substr($frac, 0, 4);

            if (trim($restoExtra, '0') !== '') {
                throw new InvalidArgumentException('Valor monetário com mais de 2 casas decimais.');
            }
        }

        $doisPrimeiros = substr($frac, 0, 2);
        $resto = substr($frac, 2);

        if (trim($resto, '0') !== '') {
            throw new InvalidArgumentException('Valor monetário com mais de 2 casas decimais.');
        }

        $centavos = ((int) $inteiro) * 100 + (int) $doisPrimeiros;

        return $negativo ? -$centavos : $centavos;
    }

    /**
     * Distribui `$ajusteCentavos` entre as linhas proporcionalmente ao bruto,
     * pelo maior resto com empate pelo menor índice (D6).
     *
     * @param  list<int>  $brutosCentavos
     * @return list<int>
     */
    public static function ratear(array $brutosCentavos, int $ajusteCentavos): array
    {
        $brutos = array_values(array_map(static fn ($v): int => (int) $v, $brutosCentavos));
        $total = array_sum($brutos);

        if ($total === 0) {
            if ($ajusteCentavos !== 0) {
                throw new InvalidArgumentException('Não é possível ratear ajuste sobre bruto total zero.');
            }

            foreach ($brutos as $bruto) {
                if ($bruto < 0) {
                    throw new InvalidArgumentException('Rateio deixaria linha negativa.');
                }
            }

            return array_map(static fn (): int => 0, $brutos);
        }

        if ($total < 0) {
            throw new InvalidArgumentException('Bruto total inválido.');
        }

        $quotientes = [];
        $restos = [];
        $somaQuotientes = 0;

        foreach ($brutos as $indice => $bruto) {
            $numerador = $ajusteCentavos * $bruto;
            $q = intdiv($numerador, $total);
            $r = $numerador - $q * $total;

            if ($r < 0) {
                $q -= 1;
                $r += $total;
            }

            $quotientes[$indice] = $q;
            $restos[$indice] = $r;
            $somaQuotientes += $q;
        }

        $sobra = $ajusteCentavos - $somaQuotientes;
        $indices = array_keys($brutos);

        usort($indices, static function (int $a, int $b) use ($restos): int {
            $porResto = $restos[$b] <=> $restos[$a];

            return $porResto !== 0 ? $porResto : $a <=> $b;
        });

        foreach ($indices as $indice) {
            if ($sobra <= 0) {
                break;
            }

            $quotientes[$indice] += 1;
            $sobra -= 1;
        }

        if ($sobra !== 0) {
            throw new InvalidArgumentException('Não foi possível fechar o rateio.');
        }

        $linhas = [];

        foreach ($brutos as $indice => $bruto) {
            $linha = $bruto + $quotientes[$indice];

            if ($linha < 0) {
                throw new InvalidArgumentException('Rateio deixaria linha negativa.');
            }

            $linhas[] = $linha;
        }

        return $linhas;
    }

    /**
     * @return array{valorUnitarioCentavos: int, descontoCentavos: int}
     */
    public static function linhaDeEmissao(int $linhaCentavos, int $quantidade): array
    {
        if ($quantidade < 1) {
            throw new InvalidArgumentException('A quantidade deve ser pelo menos 1.');
        }

        if ($linhaCentavos < 0) {
            throw new InvalidArgumentException('A linha não pode ser negativa.');
        }

        $valorUnitario = intdiv($linhaCentavos + $quantidade - 1, $quantidade);
        $desconto = $quantidade * $valorUnitario - $linhaCentavos;

        return [
            'valorUnitarioCentavos' => $valorUnitario,
            'descontoCentavos' => $desconto,
        ];
    }

    public static function formatarCentavos(int $centavos, int $casas): string
    {
        if ($casas < 0) {
            throw new InvalidArgumentException('Casas decimais inválidas.');
        }

        $sinal = $centavos < 0 ? '-' : '';
        $absoluto = abs($centavos);
        $inteiro = intdiv($absoluto, 100);
        $resto = $absoluto % 100;

        if ($casas === 0) {
            return $sinal.(string) $inteiro;
        }

        if ($casas === 1) {
            return $sinal.$inteiro.'.'.intdiv($resto, 10);
        }

        $fracao = str_pad((string) $resto, 2, '0', STR_PAD_LEFT).str_repeat('0', $casas - 2);

        return $sinal.$inteiro.'.'.$fracao;
    }
}
