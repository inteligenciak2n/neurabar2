<?php

namespace App\Actions\NotaFlows;

use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use App\Models\Settings\VenueFiscalSettings;
use App\Services\NotaFlows\CatalogoFiscalResolver;
use App\Support\NotaFlows\CatalogoFiscalRegras;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lista produtos e combos ativos que bloqueariam a emissão (T4.6, D11).
 *
 * Sem cache: lê do banco a cada chamada (P4).
 */
final class ConsultarPendenciasCatalogoFiscalAction
{
    public function __construct(
        private readonly CatalogoFiscalResolver $resolver,
    ) {}

    /**
     * @return array{total: int, itens: list<array{tipo: 'produto'|'combo', id: string, nome: string, campos: list<string>}>, venue: list<string>}
     */
    public function execute(?VenueFiscalSettings $padroes): array
    {
        $venue = $this->pendenciasDoVenue($padroes);
        $itens = [];

        Product::query()->where('active', true)->chunkById(200, function (Collection $produtos) use ($padroes, &$itens): void {
            foreach ($produtos as $produto) {
                $this->coletar('produto', $produto, $padroes, $itens);
            }
        });

        Combo::query()->where('active', true)->chunkById(200, function (Collection $combos) use ($padroes, &$itens): void {
            foreach ($combos as $combo) {
                $this->coletar('combo', $combo, $padroes, $itens);
            }
        });

        return [
            'total' => count($itens),
            'itens' => $itens,
            'venue' => $venue,
        ];
    }

    /**
     * @param  list<array{tipo: 'produto'|'combo', id: string, nome: string, campos: list<string>}>  $itens
     */
    private function coletar(string $tipo, Product|Combo $modelo, ?VenueFiscalSettings $padroes, array &$itens): void
    {
        try {
            $this->resolver->resolver($modelo, $padroes);
        } catch (CatalogoFiscalIncompletoException $e) {
            $campos = [];

            foreach ($e->pendencias() as $pendencia) {
                if ($pendencia['origem'] === 'venue') {
                    continue;
                }

                foreach ($pendencia['campos'] as $campo) {
                    if (! in_array($campo, $campos, true)) {
                        $campos[] = $campo;
                    }
                }
            }

            $itens[] = [
                'tipo' => $tipo,
                'id' => (string) $modelo->getKey(),
                'nome' => (string) $modelo->name,
                'campos' => $campos,
            ];
        }
    }

    /**
     * @return list<string>
     */
    private function pendenciasDoVenue(?VenueFiscalSettings $padroes): array
    {
        if ($padroes === null) {
            return ['crt', 'cfop', 'unidade', 'origem', 'perfil_tributario'];
        }

        $atributos = $padroes->getAttributes();
        $crtBruto = $atributos['crt'] ?? null;
        $crt = $crtBruto === null ? null : (int) $crtBruto;
        $pendencias = [];

        if (! in_array($crt, [1, 3], true)) {
            $pendencias[] = 'crt';
        }

        $defaults = [
            'cfop' => 'cfop_padrao',
            'unidade' => 'unidade_padrao',
            'origem' => 'origem_padrao',
            'perfil_tributario' => 'perfil_tributario_padrao',
        ];

        foreach ($defaults as $campo => $chave) {
            $valor = CatalogoFiscalRegras::normalizarCampo($campo, $atributos[$chave] ?? null);

            if (! CatalogoFiscalRegras::valorValido($campo, $valor)) {
                $pendencias[] = $campo;
            }
        }

        if ($crt === 1) {
            $csosn = CatalogoFiscalRegras::normalizarCampo('csosn', $atributos['csosn_padrao'] ?? null);

            if (! CatalogoFiscalRegras::valorValido('csosn', $csosn)) {
                $pendencias[] = 'csosn';
            }
        }

        return $pendencias;
    }
}
