<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\AttendanceStatus;
use App\Enums\FiscalNoteEstado;
use App\Models\Fiscal\FiscalNote;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\VenueSettings;
use Illuminate\Support\Str;
use Tests\Feature\NotaFlows\Concerns\PreparaEmissaoNfce;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Fechamento com CPF grava o documento antes do hook de emissão automática (T11.2, D3).
 *
 * Referência do plano: FechamentoComCpfDisparaEmissaoComDestinatarioTest.
 */
class FechamentoComCpfDisparaEmissaoComDestinatarioTest extends TestCase
{
    use PreparaEmissaoNfce;
    use RefreshAllDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iniciarNotaFlows();
    }

    public function test_fechamento_com_cpf_dispara_emissao_com_destinatario(): void
    {
        $venue = $this->criarVenueComFiscal(settingsOverrides: ['nfce_gatilho_salao' => 'automatico']);

        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->comDadosFiscais()->create([
            'category_id' => $category->id,
            'price' => 10.00,
        ]);

        $attendance = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'party_size' => 0,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $attendance->id,
            'order_number' => 1,
            'status' => 'open',
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10.00,
        ]);

        $this->fake->responder('POST', '/v1/nfce', $this->respostaNfcePendente((string) Str::uuid()));

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'customer_document' => '529.982.247-25',
            'methods' => [['type' => 'cash', 'amount' => '10.00']],
        ])->assertRedirect();

        $this->assertSame(AttendanceStatus::Closed, $attendance->fresh()->status);

        $nota = FiscalNote::withoutGlobalScopes()->where('attendance_id', $attendance->id)->first();
        $this->assertNotNull($nota);
        $this->assertSame(FiscalNoteEstado::Pendente, $nota->estado);

        $requisicoes = $this->fake->requisicoes();
        $this->assertCount(1, $requisicoes);
        $this->assertSame(
            ['documento' => '52998224725', 'indicador_ie' => 9],
            $requisicoes[0]['corpo']['destinatario'],
        );
    }
}
