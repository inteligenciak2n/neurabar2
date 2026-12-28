<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Combo;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\OrderItem;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Models e proteção de mass assignment do catálogo fiscal (T4.1, D9).
 *
 * Referência do plano: CatalogoFiscalModelTest.
 */
class CatalogoFiscalModelTest extends TestCase
{
    use RefreshAllDatabases;

    /**
     * @return array<string, mixed>
     */
    private function dadosFiscais(): array
    {
        return [
            'ncm' => '21069090',
            'cfop' => '5102',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfil_tributario' => 'padrao',
            'gtin' => '7891234567895',
        ];
    }

    public function test_produto_ignora_campos_fiscais_em_mass_assignment(): void
    {
        $produto = new Product;
        $produto->fill($this->dadosFiscais());

        foreach (array_keys($this->dadosFiscais()) as $campo) {
            $this->assertNull($produto->getAttribute($campo), "Campo {$campo} não deveria ser fillable.");
        }
    }

    public function test_combo_ignora_campos_fiscais_em_mass_assignment(): void
    {
        $combo = new Combo;
        $combo->fill($this->dadosFiscais());

        foreach (array_keys($this->dadosFiscais()) as $campo) {
            $this->assertNull($combo->getAttribute($campo), "Campo {$campo} não deveria ser fillable.");
        }
    }

    public function test_order_item_snapshot_fora_do_fillable_e_cast_array(): void
    {
        $item = new OrderItem;
        $item->fill(['fiscal_snapshot' => ['versao' => 1]]);
        $this->assertNull($item->fiscal_snapshot);

        $persistido = OrderItem::factory()->create();
        $persistido->fiscal_snapshot = ['versao' => 1, 'origem_item' => 'produto'];
        $persistido->save();

        $recarregado = $persistido->fresh();

        $this->assertIsArray($recarregado->fiscal_snapshot);
        $this->assertSame(1, $recarregado->fiscal_snapshot['versao']);
        $this->assertSame('produto', $recarregado->fiscal_snapshot['origem_item']);
    }

    public function test_rota_de_cardapio_nao_altera_campos_fiscais(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $this->loginAs(UserRole::Owner, $venue);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $categoria = Category::factory()->create(['menu_id' => $menu->id]);
        $produto = Product::factory()->create(['category_id' => $categoria->id]);

        $this->put(route('menu.products.update', $produto), [
            'name' => 'Cerveja Artesanal',
            'price' => 18.5,
            'category_id' => $categoria->id,
            'ncm' => '22030000',
            'cfop' => '5405',
            'unidade' => 'UN',
            'origem' => 0,
            'csosn' => '102',
            'perfil_tributario' => 'monofasico_pis_cofins',
            'gtin' => '7891234567895',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $produto = $produto->fresh();

        $this->assertSame('Cerveja Artesanal', $produto->name);
        $this->assertNull($produto->ncm);
        $this->assertNull($produto->cfop);
        $this->assertNull($produto->unidade);
        $this->assertNull($produto->origem);
        $this->assertNull($produto->csosn);
        $this->assertNull($produto->perfil_tributario);
        $this->assertNull($produto->gtin);
    }
}
