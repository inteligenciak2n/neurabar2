<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Confere se os 2 primeiros dígitos do código IBGE do município (7 dígitos)
 * correspondem ao código IBGE da UF informada (D9, sem consulta externa).
 */
final class CodigoMunicipioDaUf implements DataAwareRule, ValidationRule
{
    /**
     * Código IBGE da UF (também é o prefixo de 2 dígitos dos municípios da UF).
     *
     * @var array<string, string>
     */
    public const CODIGO_IBGE_POR_UF = [
        'AC' => '12',
        'AL' => '27',
        'AP' => '16',
        'AM' => '13',
        'BA' => '29',
        'CE' => '23',
        'DF' => '53',
        'ES' => '32',
        'GO' => '52',
        'MA' => '21',
        'MT' => '51',
        'MS' => '50',
        'MG' => '31',
        'PA' => '15',
        'PB' => '25',
        'PR' => '41',
        'PE' => '26',
        'PI' => '22',
        'RJ' => '33',
        'RN' => '24',
        'RS' => '43',
        'RO' => '11',
        'RR' => '14',
        'SC' => '42',
        'SP' => '35',
        'SE' => '28',
        'TO' => '17',
    ];

    /**
     * @var array<string, mixed>
     */
    private array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @return list<string>
     */
    public static function ufs(): array
    {
        return array_keys(self::CODIGO_IBGE_POR_UF);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $uf = $this->data['uf'] ?? null;

        if (! is_string($uf) || ! isset(self::CODIGO_IBGE_POR_UF[$uf])) {
            $fail('Select a valid state (UF) before informing the municipality code.');

            return;
        }

        $codigo = is_int($value) || is_string($value) ? (string) $value : '';

        if (preg_match('/^\d{7}$/', $codigo) !== 1
            || substr($codigo, 0, 2) !== self::CODIGO_IBGE_POR_UF[$uf]) {
            $fail('The municipality code does not belong to the selected state.');
        }
    }
}
