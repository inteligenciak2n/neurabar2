<?php

namespace Tests\Feature\NotaFlows;

use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\GuestTokenService;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Captura do CPF/CNPJ no delivery e no pagamento do salão antes do fechamento (T11.2, D3).
 *
 * Referência do plano: CapturaDocumentoConsumidorTest.
 */
class CapturaDocumentoConsumidorTest extends TestCase
{
    use RefreshAllDatabases;

    private const CPF = '52998224725';

    private const CPF_MASCARADO = '529.982.247-25';

    /**
     * @return array{venue: Venue, attendance: Attendance}
     */
    private function criarComandaAberta(Venue $venue, float $preco = 20.00): Attendance
    {
        $attendance = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'party_size' => 0,
        ]);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => $preco]);
        $order = Order::factory()->create(['attendance_id' => $attendance->id]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => $preco,
        ]);

        return $attendance;
    }

    private function criarSettings(Venue $venue): void
    {
        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);
    }

    public function test_checkout_delivery_grava_documento(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        CorporationModule::firstOrCreate(
            ['corporation_id' => $venue->corporation_id, 'module_code' => ModuleCode::Delivery->value],
            ['status' => ModuleStatus::Active, 'started_at' => now()],
        );
        VenueModule::factory()->create([
            'venue_id' => $venue->id,
            'module_code' => ModuleCode::Delivery->value,
            'status' => ModuleStatus::Active,
        ]);
        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'service_fee_percent' => 0,
            'accepted_delivery_payment_methods' => ['cash'],
        ]);
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'price' => 20,
            'active' => true,
        ]);
        $token = app(GuestTokenService::class)->encodeVenueOnly($venue);

        $this->postJson("/delivery/{$token}/orders", [
            'fulfillment_type' => 'pickup',
            'customer' => ['name' => 'Maria Silva', 'phone' => '11999998888'],
            'customer_document' => self::CPF_MASCARADO,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'methods' => [['type' => 'cash', 'amount' => 20]],
        ])->assertCreated();

        $attendance = Attendance::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->firstOrFail();

        $this->assertSame(self::CPF, $attendance->customer_document);
        $this->assertSame('Maria Silva', $attendance->customer_identifier);
    }

    public function test_pagamento_salao_grava_documento_antes_de_fechar(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $this->loginAs(UserRole::Owner, $venue);
        $this->criarSettings($venue);
        $attendance = $this->criarComandaAberta($venue);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'customer_document' => self::CPF_MASCARADO,
            'methods' => [['type' => 'cash', 'amount' => '20.00']],
        ])->assertRedirect();

        $atendimento = $attendance->fresh();

        $this->assertSame('closed', $atendimento->status->value);
        $this->assertSame(self::CPF, $atendimento->customer_document);
    }

    public function test_pagamento_de_varias_comandas_aplica_a_todas(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $this->loginAs(UserRole::Owner, $venue);
        $this->criarSettings($venue);

        $location = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 10']);
        $tabs = [];
        $primary = $this->criarComandaAberta($venue);
        $companion = $this->criarComandaAberta($venue);
        $ruido = $this->criarComandaAberta($venue);

        foreach ([[$primary, '1'], [$companion, '2'], [$ruido, '3']] as [$atendimento, $codigo]) {
            $tabs[$codigo] = Tab::factory()->create([
                'venue_id' => $venue->id,
                'code' => $codigo,
            ]);
            $atendimento->update([
                'service_location_id' => $location->id,
                'tab_id' => $tabs[$codigo]->id,
            ]);
        }

        $this->post(route('payment.store', $primary->id), [
            'attendance_ids' => [$primary->id, $companion->id],
            'apply_cover' => false,
            'apply_service_fee' => false,
            'customer_document' => self::CPF,
            'methods' => [['type' => 'cash', 'amount' => 40.00]],
        ])->assertRedirect();

        $this->assertSame(self::CPF, $primary->fresh()->customer_document);
        $this->assertSame(self::CPF, $companion->fresh()->customer_document);
        $this->assertNull($ruido->fresh()->customer_document);
        $this->assertSame('closed', $primary->fresh()->status->value);
        $this->assertSame('closed', $companion->fresh()->status->value);
        $this->assertSame('open', $ruido->fresh()->status->value);
    }

    public function test_campo_vazio_nao_apaga_documento_existente(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $this->loginAs(UserRole::Owner, $venue);
        $this->criarSettings($venue);
        $attendance = $this->criarComandaAberta($venue);
        $attendance->update(['customer_document' => self::CPF]);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'customer_document' => '',
            'methods' => [['type' => 'cash', 'amount' => '20.00']],
        ])->assertRedirect();

        $this->assertSame(self::CPF, $attendance->fresh()->customer_document);
    }

    public function test_falha_no_pagamento_nao_grava_documento(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $this->loginAs(UserRole::Owner, $venue);
        $this->criarSettings($venue);
        $attendance = $this->criarComandaAberta($venue);

        $this->postJson(route('payment.store', $attendance->id), [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'customer_document' => self::CPF,
            'methods' => [['type' => 'cash', 'amount' => '25.00']],
        ])->assertStatus(422);

        $atendimento = $attendance->fresh();

        $this->assertNull($atendimento->customer_document);
        $this->assertSame('open', $atendimento->status->value);
        $this->assertNull($atendimento->payment);
    }
}
