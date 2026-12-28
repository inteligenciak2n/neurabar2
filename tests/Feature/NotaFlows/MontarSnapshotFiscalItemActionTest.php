<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\MontarSnapshotFiscalItemAction;
use App\Exceptions\NotaFlows\CatalogoFiscalIncompletoException;
use App\Models\Menu\Combo;
use App\Models\Menu\ModifierOption;
use App\Models\Menu\Product;
use App\Models\Menu\ProductVariation;
use App\Models\Orders\OrderItem;
use App\Models\Orders\OrderItemModifier;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\SnapshotFiscalItem;
use InvalidArgumentException;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Snapshot fiscal `versao: 1` (T4.5, D6, D7, D8, D10).
 *
 * Referência do plano: MontarSnapshotFiscalItemActionTest.
 */
class MontarSnapshotFiscalItemActionTest extends TestCase
{
    use RefreshAllDatabases;

    private function action(): MontarSnapshotFiscalItemAction
    {
        return app(MontarSnapshotFiscalItemAction::class);
    }

    private function settings(array $atributos = []): VenueFiscalSettings
    {
        $venue = Venue::factory()->create();

        return VenueFiscalSettings::factory()->comPadroesDoCatalogo()->create(array_merge([
            'venue_id' => $venue->id,
            'crt' => 1,
        ], $atributos));
    }

    /**
     * @param  array<string, mixed>  $atributos
     */
    private function itemDeProduto(Product $produto, array $atributos = []): OrderItem
    {
        return OrderItem::factory()->create(array_merge([
            'product_id' => $produto->id,
            'unit_price' => '10.00',
            'quantity' => 1,
        ], $atributos));
    }

    public function test_snapshot_v1_tem_as_chaves_exatas(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $item = $this->itemDeProduto($produto);
        $settings = $this->settings();

        $snapshot = $this->action()->execute($item, $settings);

        $esperadas = [
            'versao',
            'gerado_em',
            'origem_item',
            'origem_id',
            'crt',
            'codigo',
            'descricao',
            'ncm',
            'cfop',
            'unidade',
            'gtin',
            'origem',
            'perfil_tributario',
            'csosn',
            'tributacao',
            'fontes',
        ];
        $chaves = array_keys($snapshot);
        sort($chaves);
        sort($esperadas);

        $this->assertSame($esperadas, $chaves);
        $this->assertSame(1, $snapshot['versao']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $snapshot['gerado_em']);
        $this->assertSame('produto', $snapshot['origem_item']);
        $this->assertSame((string) $produto->id, $snapshot['origem_id']);
        $this->assertSame(1, $snapshot['crt']);
        $this->assertSame((string) $produto->id, $snapshot['codigo']);
        $this->assertSame($produto->name, $snapshot['descricao']);
        $this->assertSame('21069090', $snapshot['ncm']);
        $this->assertSame('5102', $snapshot['cfop']);
        $this->assertSame('UN', $snapshot['unidade']);
        $this->assertNull($snapshot['gtin']);
        $this->assertSame(0, $snapshot['origem']);
        $this->assertSame('padrao', $snapshot['perfil_tributario']);
        $this->assertSame('102', $snapshot['csosn']);
        $this->assertSame([
            'icms' => ['origem' => 0, 'csosn' => '102'],
            'pis' => ['cst' => '49'],
            'cofins' => ['cst' => '49'],
        ], $snapshot['tributacao']);
        $this->assertIsArray($snapshot['fontes']);
    }

    public function test_descricao_inclui_variacao_e_trunca_em_120_multibyte(): void
    {
        $produto = Product::factory()->comDadosFiscais()->state(['name' => 'Pão de Queijo'])->create();
        $variacao = ProductVariation::factory()->create([
            'product_id' => $produto->id,
            'name' => "Grande\nsabor",
        ]);
        $item = $this->itemDeProduto($produto, ['variation_id' => $variacao->id]);

        $snapshot = $this->action()->execute($item, $this->settings());

        $this->assertSame('Pão de Queijo - Grande sabor', $snapshot['descricao']);
        $this->assertStringNotContainsString("\n", $snapshot['descricao']);

        $longo = Product::factory()->comDadosFiscais()->state(['name' => str_repeat('á', 200)])->create();
        $itemLongo = $this->itemDeProduto($longo);

        $snapshotLongo = $this->action()->execute($itemLongo, $this->settings());

        $this->assertSame(120, mb_strlen($snapshotLongo['descricao']));
        $this->assertSame(str_repeat('á', 120), $snapshotLongo['descricao']);
    }

    public function test_codigo_e_o_uuid_do_produto_ou_do_combo(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $itemProduto = $this->itemDeProduto($produto);

        $snapshotProduto = $this->action()->execute($itemProduto, $this->settings());
        $this->assertSame((string) $produto->id, $snapshotProduto['codigo']);
        $this->assertSame('produto', $snapshotProduto['origem_item']);

        $combo = Combo::factory()->comDadosFiscais()->create();
        $itemCombo = OrderItem::factory()->create([
            'product_id' => null,
            'combo_id' => $combo->id,
            'unit_price' => '20.00',
        ]);

        $snapshotCombo = $this->action()->execute($itemCombo, $this->settings());
        $this->assertSame((string) $combo->id, $snapshotCombo['codigo']);
        $this->assertSame('combo', $snapshotCombo['origem_item']);
        $this->assertSame((string) $combo->id, $snapshotCombo['origem_id']);
    }

    public function test_fontes_registram_item_e_padrao_venue(): void
    {
        $produto = Product::factory()->state(['ncm' => '22030000'])->create();
        $item = $this->itemDeProduto($produto);

        $snapshot = $this->action()->execute($item, $this->settings());

        $this->assertSame('item', $snapshot['fontes']['ncm']);
        $this->assertSame('padrao_venue', $snapshot['fontes']['cfop']);
        $this->assertSame('padrao_venue', $snapshot['fontes']['unidade']);
        $this->assertSame('padrao_venue', $snapshot['fontes']['origem']);
        $this->assertSame('padrao_venue', $snapshot['fontes']['csosn']);
        $this->assertSame('padrao_venue', $snapshot['fontes']['perfil_tributario']);
    }

    public function test_execute_nao_persiste_nada(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $item = $this->itemDeProduto($produto);

        $this->action()->execute($item, $this->settings());

        $recarregado = $item->fresh();
        $this->assertNull($recarregado->fiscal_snapshot);
        $this->assertNull($recarregado->fiscal_snapshot_gravado_em);
        $this->assertFalse($recarregado->possuiSnapshotFiscal());
    }

    public function test_item_incompleto_lanca_e_nao_gera_snapshot(): void
    {
        $produto = Product::factory()->create();
        $item = $this->itemDeProduto($produto);
        $settings = $this->settings();
        $settings->forceFill(['ncm_padrao' => null]);

        try {
            $this->action()->execute($item, $settings);
            $this->fail('Deveria lançar CatalogoFiscalIncompletoException.');
        } catch (CatalogoFiscalIncompletoException $e) {
            $this->assertSame('catalogo_fiscal_incompleto', $e->codigo());
            $campos = array_merge(...array_map(static fn (array $p): array => $p['campos'], $e->pendencias()));
            $this->assertContains('ncm', $campos);
        }

        $this->assertNull($item->fresh()->fiscal_snapshot);
    }

    public function test_execute_para_todos_e_tudo_ou_nada(): void
    {
        $produtoA = Product::factory()->comDadosFiscais()->state(['ncm' => '22030000'])->create();
        $produtoB = Product::factory()->comDadosFiscais()->state(['ncm' => '22030000'])->create();
        $produtoC = Product::factory()->create();

        $itemA = $this->itemDeProduto($produtoA);
        $itemB = $this->itemDeProduto($produtoB);
        $itemC = $this->itemDeProduto($produtoC);

        $settings = $this->settings();
        $settings->forceFill(['ncm_padrao' => null]);

        try {
            $this->action()->executeParaTodos(collect([$itemA, $itemB, $itemC]), $settings);
            $this->fail('Deveria lançar CatalogoFiscalIncompletoException.');
        } catch (CatalogoFiscalIncompletoException $e) {
            $pendencias = $e->pendencias();
            $this->assertCount(1, $pendencias);
            $this->assertSame((string) $produtoC->id, $pendencias[0]['id']);
            $this->assertSame(['ncm'], $pendencias[0]['campos']);
        }

        foreach ([$itemA, $itemB, $itemC] as $item) {
            $this->assertNull($item->fresh()->fiscal_snapshot);
        }
    }

    public function test_valor_unitario_soma_adicionais_em_string_de_4_casas(): void
    {
        $produto = Product::factory()->create();
        $item = $this->itemDeProduto($produto, ['unit_price' => '10.00']);

        foreach (['2.50', '0.30'] as $extra) {
            OrderItemModifier::factory()->create([
                'order_item_id' => $item->id,
                'modifier_option_id' => ModifierOption::factory(),
                'extra_price_snapshot' => $extra,
            ]);
        }

        $this->assertSame('12.8000', SnapshotFiscalItem::valorUnitarioComAdicionais($item->fresh()));

        $itemFloat = $this->itemDeProduto($produto, ['unit_price' => '0.10']);
        OrderItemModifier::factory()->create([
            'order_item_id' => $itemFloat->id,
            'modifier_option_id' => ModifierOption::factory(),
            'extra_price_snapshot' => '0.20',
        ]);

        $this->assertSame('0.3000', SnapshotFiscalItem::valorUnitarioComAdicionais($itemFloat->fresh()));
    }

    public function test_para_item_emissao_formata_quantidade_valor_desconto_e_gtin(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $item = $this->itemDeProduto($produto);
        $snapshot = $this->action()->execute($item, $this->settings());

        $emissao = SnapshotFiscalItem::paraItemEmissao($snapshot, 3, '12.8', '5');

        $this->assertSame('3.0000', $emissao['quantidade']);
        $this->assertSame('12.8000', $emissao['valor_unitario']);
        $this->assertSame('5.00', $emissao['desconto']);
        $this->assertArrayNotHasKey('gtin', $emissao);

        $snapshot['gtin'] = '7891234567895';
        $emissaoComGtin = SnapshotFiscalItem::paraItemEmissao($snapshot, 1, '10.00');

        $this->assertSame('7891234567895', $emissaoComGtin['gtin']);
        $this->assertSame('0.00', $emissaoComGtin['desconto']);
    }

    public function test_para_item_emissao_recusa_versao_desconhecida(): void
    {
        $snapshot = ['versao' => 2, 'codigo' => 'x'];

        $this->expectException(InvalidArgumentException::class);
        SnapshotFiscalItem::paraItemEmissao($snapshot, 1, '10.00');
    }

    public function test_para_item_emissao_recusa_quantidade_menor_que_um(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $item = $this->itemDeProduto($produto);
        $snapshot = $this->action()->execute($item, $this->settings());

        $this->expectException(InvalidArgumentException::class);
        SnapshotFiscalItem::paraItemEmissao($snapshot, 0, '10.00');
    }
}
