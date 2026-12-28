<?php

namespace Tests\Feature\NotaFlows;

use App\Actions\NotaFlows\AtualizarDadosFiscaisProdutoAction;
use App\Actions\NotaFlows\MontarSnapshotFiscalItemAction;
use App\Exceptions\NotaFlows\SnapshotFiscalJaGravadoException;
use App\Models\Menu\Product;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueFiscalSettings;
use App\Models\Tenant\Venue;
use App\Support\NotaFlows\SnapshotFiscalItem;
use Illuminate\Support\Carbon;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Persistência imutável do snapshot fiscal no OrderItem (T4.5, D6).
 *
 * Referência do plano: OrderItemSnapshotFiscalTest.
 */
class OrderItemSnapshotFiscalTest extends TestCase
{
    use RefreshAllDatabases;

    private function settings(): VenueFiscalSettings
    {
        $venue = Venue::factory()->create();

        return VenueFiscalSettings::factory()->comPadroesDoCatalogo()->create([
            'venue_id' => $venue->id,
            'crt' => 1,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Product $produto): array
    {
        $item = OrderItem::factory()->create([
            'product_id' => $produto->id,
            'unit_price' => '10.00',
        ]);

        return app(MontarSnapshotFiscalItemAction::class)->execute($item, $this->settings());
    }

    private function item(): OrderItem
    {
        $produto = Product::factory()->comDadosFiscais()->create();

        return OrderItem::factory()->create([
            'product_id' => $produto->id,
            'unit_price' => '10.00',
        ]);
    }

    public function test_grava_snapshot_e_timestamp(): void
    {
        $item = $this->item();
        $produto = $item->product;
        $snapshot = $this->snapshot($produto);

        $item->gravarSnapshotFiscal($snapshot);

        $recarregado = $item->fresh();
        $this->assertTrue($recarregado->possuiSnapshotFiscal());
        $this->assertSame($snapshot, $recarregado->fiscal_snapshot);
        $this->assertNotNull($recarregado->fiscal_snapshot_gravado_em);
        $this->assertInstanceOf(Carbon::class, $recarregado->fiscal_snapshot_gravado_em);
    }

    public function test_segunda_gravacao_sem_substituir_lanca(): void
    {
        $item = $this->item();
        $original = $this->snapshot($item->product);
        $item->gravarSnapshotFiscal($original);

        $outro = $original;
        $outro['ncm'] = '22030000';

        try {
            $item->gravarSnapshotFiscal($outro);
            $this->fail('Deveria lançar SnapshotFiscalJaGravadoException.');
        } catch (SnapshotFiscalJaGravadoException $e) {
            $this->assertSame('snapshot_fiscal_ja_gravado', $e->codigo());
        }

        $this->assertSame($original, $item->fresh()->fiscal_snapshot);
    }

    public function test_substituir_true_troca_o_snapshot(): void
    {
        $item = $this->item();
        $original = $this->snapshot($item->product);
        $item->gravarSnapshotFiscal($original);

        $novo = $original;
        $novo['ncm'] = '22030000';

        $item->gravarSnapshotFiscal($novo, true);

        $recarregado = $item->fresh();
        $this->assertSame('22030000', $recarregado->fiscal_snapshot['ncm']);
        $this->assertSame($novo, $recarregado->fiscal_snapshot);
    }

    public function test_edicao_do_catalogo_nao_altera_snapshot_gravado(): void
    {
        $produto = Product::factory()->comDadosFiscais()->create();
        $item = OrderItem::factory()->create([
            'product_id' => $produto->id,
            'unit_price' => '10.00',
        ]);

        $snapshot = app(MontarSnapshotFiscalItemAction::class)->execute($item, $this->settings());
        $item->gravarSnapshotFiscal($snapshot);

        app(AtualizarDadosFiscaisProdutoAction::class)->execute($produto, ['ncm' => '22030000']);

        $recarregado = $item->fresh();
        $this->assertSame('21069090', $recarregado->fiscal_snapshot['ncm']);
        $this->assertSame('22030000', $produto->fresh()->ncm);

        $emissao = SnapshotFiscalItem::paraItemEmissao($recarregado->fiscal_snapshot, 1, '10.00');
        $this->assertSame('21069090', $emissao['ncm']);
    }
}
