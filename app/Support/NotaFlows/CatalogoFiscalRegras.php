<?php

namespace App\Support\NotaFlows;

use Closure;
use Illuminate\Validation\Rule;

/**
 * Fonte única dos formatos e regras do catálogo fiscal (T4.2, D3, D4, D5).
 *
 * Reutilizada pelos requests HTTP, pelo resolver e pelo montador da matriz D4.
 */
final class CatalogoFiscalRegras
{
    /**
     * @var list<string>
     */
    public const CAMPOS_ITEM = [
        'ncm',
        'cfop',
        'unidade',
        'origem',
        'csosn',
        'perfil_tributario',
        'gtin',
    ];

    /**
     * @var list<string>
     */
    public const CAMPOS_PADROES = [
        'ncm_padrao',
        'cfop_padrao',
        'unidade_padrao',
        'origem_padrao',
        'csosn_padrao',
        'perfil_tributario_padrao',
    ];

    /**
     * @var list<string>
     */
    public const CSOSN_MLP = ['102', '103', '300', '400'];

    /**
     * @var list<string>
     */
    public const PERFIS = ['padrao', 'monofasico_pis_cofins'];

    public const MENSAGEM_NCM = 'The NCM must have 8 digits.';

    public const MENSAGEM_CFOP = 'NFC-e only accepts CFOP codes starting with 5.';

    public const MENSAGEM_UNIDADE = 'The unit must have 1 to 6 letters or digits.';

    public const MENSAGEM_ORIGEM = 'The origin must be an integer between 0 and 8.';

    public const MENSAGEM_CSOSN = 'The CSOSN is not supported by NFC-e.';

    public const MENSAGEM_PERFIL = 'The tax profile is invalid.';

    public const MENSAGEM_GTIN = 'The GTIN must have 8, 12, 13 or 14 digits and a valid check digit.';

    /**
     * Regras Laravel dos 7 campos fiscais do item (todos nullable = herdam).
     *
     * @return array<string, list<mixed>>
     */
    public static function regrasItem(): array
    {
        return [
            'ncm' => self::regraNcm(true),
            'cfop' => self::regraCfop(true),
            'unidade' => self::regraUnidade(true),
            'origem' => ['nullable', 'integer', 'between:0,8'],
            'csosn' => ['nullable', 'string', Rule::in(self::CSOSN_MLP)],
            'perfil_tributario' => ['nullable', 'string', Rule::in(self::PERFIS)],
            'gtin' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! self::gtinValido($value)) {
                    $fail(self::MENSAGEM_GTIN);
                }
            }],
        ];
    }

    /**
     * Regras Laravel dos 6 padrões do venue (5 obrigatórios; `ncm_padrao` opcional).
     *
     * @return array<string, list<mixed>>
     */
    public static function regrasPadroes(): array
    {
        return [
            'ncm_padrao' => self::regraNcm(true),
            'cfop_padrao' => self::regraCfop(false),
            'unidade_padrao' => self::regraUnidade(false),
            'origem_padrao' => ['required', 'integer', 'between:0,8'],
            'csosn_padrao' => ['required', 'string', Rule::in(self::CSOSN_MLP)],
            'perfil_tributario_padrao' => ['required', 'string', Rule::in(self::PERFIS)],
        ];
    }

    /**
     * Mensagens estáveis em inglês simples (traduzidas no Vue).
     *
     * @return array<string, string>
     */
    public static function mensagens(string $prefixo = ''): array
    {
        $mensagens = [
            'ncm.regex' => self::MENSAGEM_NCM,
            'ncm_padrao.regex' => self::MENSAGEM_NCM,
            'cfop.regex' => self::MENSAGEM_CFOP,
            'cfop_padrao.regex' => self::MENSAGEM_CFOP,
            'unidade.regex' => self::MENSAGEM_UNIDADE,
            'unidade_padrao.regex' => self::MENSAGEM_UNIDADE,
            'origem.integer' => self::MENSAGEM_ORIGEM,
            'origem.between' => self::MENSAGEM_ORIGEM,
            'origem_padrao.integer' => self::MENSAGEM_ORIGEM,
            'origem_padrao.between' => self::MENSAGEM_ORIGEM,
            'csosn.in' => self::MENSAGEM_CSOSN,
            'csosn_padrao.in' => self::MENSAGEM_CSOSN,
            'perfil_tributario.in' => self::MENSAGEM_PERFIL,
            'perfil_tributario_padrao.in' => self::MENSAGEM_PERFIL,
        ];

        if ($prefixo === '') {
            return $mensagens;
        }

        $prefixadas = [];

        foreach ($mensagens as $chave => $mensagem) {
            $prefixadas[$prefixo.$chave] = $mensagem;
        }

        return $prefixadas;
    }

    /**
     * Remove máscara de NCM/GTIN, normaliza unidade e converte string vazia em null.
     * Preserva ausência de chave.
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    public static function normalizar(array $dados): array
    {
        foreach ($dados as $chave => $valor) {
            if (! is_string($valor)) {
                continue;
            }

            if (in_array($chave, ['ncm', 'ncm_padrao', 'gtin'], true)) {
                $valor = preg_replace('/[.\-\s]+/', '', $valor) ?? '';
            } elseif (in_array($chave, ['unidade', 'unidade_padrao'], true)) {
                $valor = mb_strtoupper(trim($valor));
            }

            if (trim($valor) === '') {
                $valor = null;
            }

            $dados[$chave] = $valor;
        }

        return $dados;
    }

    /**
     * Normaliza um único campo escalar.
     */
    public static function normalizarCampo(string $campo, mixed $valor): mixed
    {
        if ($valor === null) {
            return null;
        }

        $normalizado = self::normalizar([$campo => $valor]);

        return $normalizado[$campo] ?? null;
    }

    /**
     * Valida um valor já normalizado contra as regras do campo.
     */
    public static function valorValido(string $campo, mixed $valor): bool
    {
        if ($valor === null) {
            return false;
        }

        return match ($campo) {
            'ncm' => is_string($valor) && preg_match('/^(?!00000000)[0-9]{8}$/', $valor) === 1,
            'cfop' => is_string($valor) && preg_match('/^5[0-9]{3}$/', $valor) === 1,
            'unidade' => is_string($valor) && preg_match('/^[A-Z0-9]{1,6}$/', $valor) === 1,
            'origem' => (is_int($valor) || (is_string($valor) && preg_match('/^-?[0-9]+$/', $valor) === 1))
                && (int) $valor >= 0
                && (int) $valor <= 8,
            'csosn' => is_string($valor) && in_array($valor, self::CSOSN_MLP, true),
            'perfil_tributario' => is_string($valor) && in_array($valor, self::PERFIS, true),
            'gtin' => is_string($valor) && self::gtinValido($valor),
            default => false,
        };
    }

    /**
     * GTIN (8, 12, 13 ou 14 dígitos) com dígito verificador GS1.
     */
    public static function gtinValido(string $gtin): bool
    {
        if (preg_match('/^[0-9]+$/', $gtin) !== 1) {
            return false;
        }

        $tamanho = strlen($gtin);

        if (! in_array($tamanho, [8, 12, 13, 14], true)) {
            return false;
        }

        $corpo = substr($gtin, 0, -1);
        $digitoVerificador = (int) $gtin[$tamanho - 1];
        $soma = 0;
        $peso = 3;

        for ($indice = strlen($corpo) - 1; $indice >= 0; $indice--) {
            $soma += ((int) $corpo[$indice]) * $peso;
            $peso = $peso === 3 ? 1 : 3;
        }

        return ((10 - ($soma % 10)) % 10) === $digitoVerificador;
    }

    /**
     * @return list<mixed>
     */
    private static function regraNcm(bool $nullable): array
    {
        return array_values(array_filter([
            $nullable ? 'nullable' : 'required',
            'string',
            'regex:/^(?!00000000)[0-9]{8}$/',
        ]));
    }

    /**
     * @return list<mixed>
     */
    private static function regraCfop(bool $nullable): array
    {
        return array_values(array_filter([
            $nullable ? 'nullable' : 'required',
            'string',
            'regex:/^5[0-9]{3}$/',
        ]));
    }

    /**
     * @return list<mixed>
     */
    private static function regraUnidade(bool $nullable): array
    {
        return array_values(array_filter([
            $nullable ? 'nullable' : 'required',
            'string',
            'regex:/^[A-Z0-9]{1,6}$/',
        ]));
    }
}
