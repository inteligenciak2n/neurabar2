<?php

namespace App\Services\NotaFlows;

use App\Enums\PerfilTributario;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use App\Support\NotaFlows\DadosFiscaisItem;

/**
 * Monta o objeto `tributacao` do item de emissão pela matriz fechada do MLP (T4.4, D4).
 *
 * Função pura: não calcula alíquotas nem valores (RTC do provedor no CRT 3; CRT 1 não calcula).
 */
final class TributacaoItemMontador
{
    /**
     * @return array<string, mixed>
     */
    public function montar(DadosFiscaisItem $dados, int $crt, ?string $regimePisCofins = null): array
    {
        if (! in_array($crt, [1, 3], true)) {
            throw new CatalogoFiscalIncompletoException([
                [
                    'origem' => 'venue',
                    'id' => null,
                    'nome' => null,
                    'campos' => ['crt'],
                ],
            ]);
        }

        if ($crt === 1) {
            $csosn = $dados->csosn;

            if (! is_string($csosn) || ! in_array($csosn, CatalogoFiscalRegras::CSOSN_MLP, true)) {
                throw new CatalogoFiscalIncompletoException([
                    [
                        'origem' => 'item',
                        'id' => null,
                        'nome' => null,
                        'campos' => ['csosn'],
                    ],
                ]);
            }

            $cst = $dados->perfilTributario === PerfilTributario::MonofasicoPisCofins ? '04' : '49';

            return [
                'icms' => [
                    'origem' => $dados->origem,
                    'csosn' => $csosn,
                ],
                'pis' => ['cst' => $cst],
                'cofins' => ['cst' => $cst],
            ];
        }

        $tributacao = ['origem' => 'delegada'];
        $informada = [];

        if ($dados->origem !== 0) {
            $informada['icms'] = ['origem' => $dados->origem];
        }

        if ($dados->perfilTributario === PerfilTributario::MonofasicoPisCofins) {
            $informada['pis'] = ['cst' => '04'];
            $informada['cofins'] = ['cst' => '04'];
        }

        if ($informada !== []) {
            $tributacao['informada'] = $informada;
        }

        return $tributacao;
    }
}
