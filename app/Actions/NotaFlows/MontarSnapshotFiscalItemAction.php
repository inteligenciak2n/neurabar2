<?php

namespace App\Actions\NotaFlows;

use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Models\Menu\Combo;
use App\Models\Menu\Product;
use App\Models\Menu\ProductVariation;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueFiscalSettings;
use App\Services\NotaFlows\CatalogoFiscalResolver;
use App\Services\NotaFlows\TributacaoItemMontador;
use App\Support\NotaFlows\SnapshotFiscalItem;
use Illuminate\Support\Collection;

/**
 * Monta o snapshot fiscal `versao: 1` de um OrderItem (T4.5, D6, D7, D10).
 *
 * Função pura: não persiste nada e nunca lê `app('tenant')`.
 */
final class MontarSnapshotFiscalItemAction
{
    public function __construct(
        private readonly CatalogoFiscalResolver $resolver,
        private readonly TributacaoItemMontador $montador,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(OrderItem $item, ?VenueFiscalSettings $padroes): array
    {
        $dados = $this->resolver->resolverParaOrderItem($item, $padroes);
        $crt = (int) ($padroes?->crt ?? 0);
        $tributacao = $this->montador->montar($dados, $crt, $padroes?->regime_pis_cofins);

        [$origemItem, $origemId, $nome, $variacaoNome] = $this->origemDoItem($item);
        $descricao = $this->montarDescricao($nome, $variacaoNome);

        return [
            'versao' => SnapshotFiscalItem::VERSAO,
            'gerado_em' => now()->utc()->toIso8601ZuluString(),
            'origem_item' => $origemItem,
            'origem_id' => $origemId,
            'crt' => $crt,
            'codigo' => $origemId,
            'descricao' => $descricao,
            'ncm' => $dados->ncm,
            'cfop' => $dados->cfop,
            'unidade' => $dados->unidade,
            'gtin' => $dados->gtin,
            'origem' => $dados->origem,
            'perfil_tributario' => $dados->perfilTributario->value,
            'csosn' => $crt === 1 ? $dados->csosn : null,
            'tributacao' => $tributacao,
            'fontes' => $dados->fontes,
        ];
    }

    /**
     * Tudo ou nada: agrega as pendências de todos os itens em uma única exceção.
     *
     * @param  Collection<int, OrderItem>  $itens
     * @return array<string, array<string, mixed>>
     */
    public function executeParaTodos(Collection $itens, ?VenueFiscalSettings $padroes): array
    {
        $snapshots = [];
        $pendencias = [];

        foreach ($itens as $item) {
            try {
                $snapshots[(string) $item->getKey()] = $this->execute($item, $padroes);
            } catch (CatalogoFiscalIncompletoException $e) {
                foreach ($e->pendencias() as $pendencia) {
                    $pendencias[] = $pendencia;
                }
            }
        }

        if ($pendencias !== []) {
            throw new CatalogoFiscalIncompletoException($pendencias);
        }

        return $snapshots;
    }

    /**
     * @return array{0: 'produto'|'combo', 1: string, 2: string, 3: ?string}
     */
    private function origemDoItem(OrderItem $item): array
    {
        if ($item->combo_id !== null) {
            $combo = Combo::query()->whereKey($item->combo_id)->first();

            if ($combo === null) {
                throw $this->itemSemOrigem($item);
            }

            return ['combo', (string) $combo->getKey(), (string) $combo->name, null];
        }

        if ($item->product_id !== null) {
            $produto = Product::query()->whereKey($item->product_id)->first();

            if ($produto === null) {
                throw $this->itemSemOrigem($item);
            }

            $variacaoNome = null;

            if ($item->variation_id !== null) {
                $variacao = ProductVariation::query()->whereKey($item->variation_id)->first();
                $variacaoNome = $variacao?->name;
            }

            return ['produto', (string) $produto->getKey(), (string) $produto->name, $variacaoNome];
        }

        throw $this->itemSemOrigem($item);
    }

    private function montarDescricao(string $nome, ?string $variacao): string
    {
        $texto = $nome;

        if ($variacao !== null && trim($variacao) !== '') {
            $texto .= ' - '.$variacao;
        }

        $texto = preg_replace('/[\r\n]+/', ' ', $texto) ?? $texto;
        $texto = trim($texto);

        return trim(mb_substr($texto, 0, 120));
    }

    private function itemSemOrigem(OrderItem $item): CatalogoFiscalIncompletoException
    {
        return new CatalogoFiscalIncompletoException([
            [
                'origem' => 'item',
                'id' => (string) $item->getKey(),
                'nome' => null,
                'campos' => ['item_sem_origem'],
            ],
        ]);
    }
}
