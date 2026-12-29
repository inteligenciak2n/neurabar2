<?php

namespace App\Support\NotaFlows;

use App\Enums\PaymentMethod;
use App\Models\Payment\PaymentItem;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Mapa PaymentMethod -> tPag SEFAZ (D5, RD12).
 */
final class TPagMapeamento
{
    public static function forma(PaymentMethod $metodo): string
    {
        return match ($metodo) {
            PaymentMethod::Cash => '01',
            PaymentMethod::CreditCard => '03',
            PaymentMethod::DebitCard => '04',
            PaymentMethod::Pix => '17',
            PaymentMethod::Other => '99',
            PaymentMethod::TableCredit => self::formaTableCredit(),
        };
    }

    /**
     * @param  Collection<int, PaymentItem>  $itens
     * @return list<array{forma: string, centavos: int, dinheiro: bool}>
     */
    public static function agrupar(Collection $itens): array
    {
        $somas = [];

        foreach ($itens as $item) {
            $forma = self::forma($item->method);
            $somas[$forma] = ($somas[$forma] ?? 0) + RateioFiscal::centavosDe((string) $item->amount);
        }

        ksort($somas, SORT_STRING);

        $linhas = [];

        foreach ($somas as $forma => $centavos) {
            $linhas[] = [
                'forma' => (string) $forma,
                'centavos' => $centavos,
                'dinheiro' => $forma === '01',
            ];
        }

        return $linhas;
    }

    private static function formaTableCredit(): string
    {
        $valor = config('notaflows.tpag_table_credit', '05');

        if (! is_string($valor) || preg_match('/^[0-9]{2}$/', $valor) !== 1 || $valor === '90') {
            throw new InvalidArgumentException('Configuração tpag_table_credit inválida (use 2 dígitos, diferente de 90).');
        }

        return $valor;
    }
}
