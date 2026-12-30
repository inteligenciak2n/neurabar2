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
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\GuestTokenService;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

/**
 * Validação/normalização de `customer_document` nos dois fluxos (T11.1, D2, D3).
 *
 * Referência do plano: DocumentoConsumidorRequestsTest.
 */
class DocumentoConsumidorRequestsTest extends TestCase
{
    use RefreshAllDatabases;

    /**
     * @return array{venue: Venue, product: Product, token: string}
     */
    private function prepararDelivery(): array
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

        return [
            'venue' => $venue,
            'product' => $product,
            'token' => app(GuestTokenService::class)->encodeVenueOnly($venue),
        ];
    }

    /**
     * @return array{venue: Venue, attendance: Attendance}
     */
    private function prepararSalao(): array
    {
        $venue = Venue::factory()->create(['active' => true]);
        $this->loginAs(UserRole::Owner, $venue);

        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 0,
            'service_fee_percent' => 0,
        ]);

        $attendance = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'party_size' => 0,
        ]);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => 20]);
        $order = Order::factory()->create(['attendance_id' => $attendance->id]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 20,
        ]);

        return ['venue' => $venue, 'attendance' => $attendance];
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadDelivery(Product $product, mixed $documento): array
    {
        $payload = [
            'fulfillment_type' => 'pickup',
            'customer' => ['name' => 'Maria Silva', 'phone' => '11999998888'],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'methods' => [['type' => 'cash', 'amount' => 20]],
        ];

        if ($documento !== '__ausente__') {
            $payload['customer_document'] = $documento;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadSalao(Attendance $attendance, mixed $documento): array
    {
        $payload = [
            'party_size' => 0,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [['type' => 'cash', 'amount' => '20.00']],
        ];

        if ($documento !== '__ausente__') {
            $payload['customer_document'] = $documento;
        }

        return $payload;
    }

    public function test_cpf_invalido_e_barrado_nos_dois_fluxos(): void
    {
        $delivery = $this->prepararDelivery();
        $respostaDelivery = $this->postJson(
            "/delivery/{$delivery['token']}/orders",
            $this->payloadDelivery($delivery['product'], '123.456.789-00'),
        );
        $respostaDelivery->assertStatus(422)->assertJsonValidationErrors(['customer_document']);
        $this->assertStringNotContainsString('12345678900', (string) json_encode($respostaDelivery->json()));
        $this->assertSame(0, Attendance::withoutGlobalScopes()->where('venue_id', $delivery['venue']->id)->count());

        $salao = $this->prepararSalao();
        $respostaSalao = $this->postJson(
            route('payment.store', $salao['attendance']->id),
            $this->payloadSalao($salao['attendance'], '123.456.789-00'),
        );
        $respostaSalao->assertStatus(422)->assertJsonValidationErrors(['customer_document']);
        $this->assertStringNotContainsString('12345678900', (string) json_encode($respostaSalao->json()));

        $atendimento = $salao['attendance']->fresh();
        $this->assertNull($atendimento->customer_document);
        $this->assertSame('open', $atendimento->status->value);
    }

    public function test_tamanho_invalido_e_barrado(): void
    {
        $delivery = $this->prepararDelivery();
        $this->postJson(
            "/delivery/{$delivery['token']}/orders",
            $this->payloadDelivery($delivery['product'], '123456789012'),
        )->assertStatus(422)->assertJsonValidationErrors(['customer_document']);

        $salao = $this->prepararSalao();
        $this->postJson(
            route('payment.store', $salao['attendance']->id),
            $this->payloadSalao($salao['attendance'], '123456789012'),
        )->assertStatus(422)->assertJsonValidationErrors(['customer_document']);

        $this->assertNull($salao['attendance']->fresh()->customer_document);
    }

    public function test_documento_e_opcional(): void
    {
        $delivery = $this->prepararDelivery();
        $deliverySemCampo = $this->postJson(
            "/delivery/{$delivery['token']}/orders",
            $this->payloadDelivery($delivery['product'], '__ausente__'),
        );
        $deliverySemCampo->assertCreated();

        $deliveryVazio = $this->prepararDelivery();
        $deliveryVazio['product']->update(['available_for_delivery' => true]);
        $this->postJson(
            "/delivery/{$deliveryVazio['token']}/orders",
            $this->payloadDelivery($deliveryVazio['product'], '   '),
        )->assertCreated();

        $salao = $this->prepararSalao();
        $this->post(route('payment.store', $salao['attendance']->id), $this->payloadSalao($salao['attendance'], '__ausente__'))
            ->assertRedirect();
        $this->assertNull($salao['attendance']->fresh()->customer_document);

        $salaoVazio = $this->prepararSalao();
        $this->post(route('payment.store', $salaoVazio['attendance']->id), $this->payloadSalao($salaoVazio['attendance'], ''))
            ->assertRedirect();
        $this->assertNull($salaoVazio['attendance']->fresh()->customer_document);
    }

    public function test_mascara_e_normalizada_para_digitos(): void
    {
        $delivery = $this->prepararDelivery();
        $this->postJson(
            "/delivery/{$delivery['token']}/orders",
            $this->payloadDelivery($delivery['product'], '529.982.247-25'),
        )->assertCreated();

        $salao = $this->prepararSalao();
        $this->post(route('payment.store', $salao['attendance']->id), $this->payloadSalao($salao['attendance'], '529.982.247-25'))
            ->assertRedirect();
        $this->assertSame('closed', $salao['attendance']->fresh()->status->value);

        $model = new Attendance;
        $model->customer_document = '529.982.247-25';
        $this->assertSame('52998224725', $model->customer_document);
    }
}
