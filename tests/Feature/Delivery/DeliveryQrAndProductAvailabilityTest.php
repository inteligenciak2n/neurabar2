<?php

namespace Tests\Feature\Delivery;

use App\Enums\FulfillmentType;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Settings\DeliveryFeeZone;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\CorporationModule;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\GuestTokenService;
use App\Services\VenueModuleCache;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class DeliveryQrAndProductAvailabilityTest extends TestCase
{
    use RefreshAllDatabases;

    private function enableDeliveryModule(Venue $venue): void
    {
        CorporationModule::factory()->create([
            'corporation_id' => $venue->corporation_id,
            'module_code' => ModuleCode::Delivery->value,
            'status' => ModuleStatus::Active,
        ]);

        VenueModule::factory()->create([
            'venue_id' => $venue->id,
            'module_code' => ModuleCode::Delivery->value,
            'status' => ModuleStatus::Active,
        ]);

        VenueModuleCache::forget($venue);
    }

    public function test_delivery_qr_endpoints_return_png_svg_and_pdf_when_module_is_active(): void
    {
        $venue = Venue::factory()->create(['name' => 'Bar da Praia']);
        $this->enableDeliveryModule($venue);
        $this->loginAs(UserRole::Owner, $venue);

        $this->get(route('delivery.qr-png'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->get(route('delivery.qr-png', ['download' => 1]))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="qr-delivery-bar-da-praia.png"');

        $this->get(route('delivery.qr-svg'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml');

        $this->get(route('delivery.qr-pdf'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_delivery_qr_endpoints_are_blocked_without_delivery_module(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $this->get(route('delivery.qr-png'))->assertForbidden();
        $this->get(route('delivery.qr-svg'))->assertForbidden();
        $this->get(route('delivery.qr-pdf'))->assertForbidden();
    }

    public function test_menu_index_exposes_has_delivery_module_flag(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $this->get(route('menu.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Menu/Index')
                ->where('hasDeliveryModule', false)
            );

        $this->enableDeliveryModule($venue);

        $this->get(route('menu.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Menu/Index')
                ->where('hasDeliveryModule', true)
            );
    }

    public function test_owner_can_toggle_product_delivery_availability_only_when_delivery_module_is_active(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'active' => true,
            'available_for_delivery' => true,
        ]);

        // Without delivery module, toggling is forbidden
        $this->post(route('menu.products.toggle-delivery', $product->id))
            ->assertForbidden();
        $this->assertTrue($product->fresh()->available_for_delivery);

        // Enable delivery module and toggle off -> on
        $this->enableDeliveryModule($venue);

        $this->post(route('menu.products.toggle-delivery', $product->id))
            ->assertRedirect();
        $this->assertFalse($product->fresh()->available_for_delivery);

        $this->post(route('menu.products.toggle-delivery', $product->id))
            ->assertRedirect();
        $this->assertTrue($product->fresh()->available_for_delivery);
    }

    public function test_guest_delivery_menu_and_order_placement_exclude_products_unavailable_for_delivery(): void
    {
        $venue = Venue::factory()->create(['active' => true]);
        $this->enableDeliveryModule($venue);

        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'delivery_enabled' => true,
            'pickup_enabled' => true,
            'accepted_delivery_payment_methods' => ['pix', 'cash'],
        ]);

        $menu = Menu::factory()->create(['venue_id' => $venue->id, 'active' => true]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);

        $availableProduct = Product::factory()->create([
            'category_id' => $category->id,
            'name' => 'Pizza Delivery',
            'price' => 45.00,
            'active' => true,
            'available_for_delivery' => true,
        ]);

        $dineInOnlyProduct = Product::factory()->create([
            'category_id' => $category->id,
            'name' => 'Chopp da Casa',
            'price' => 15.00,
            'active' => true,
            'available_for_delivery' => false,
        ]);

        $deliveryOnlyProduct = Product::factory()->create([
            'category_id' => $category->id,
            'name' => 'Combo Exclusivo Delivery',
            'price' => 55.00,
            'active' => false,
            'available_for_delivery' => true,
        ]);

        DeliveryFeeZone::factory()->create([
            'venue_id' => $venue->id,
            'zip_code_start' => '01000000',
            'zip_code_end' => '01999999',
            'fee' => 8.00,
            'active' => true,
        ]);

        $token = app(GuestTokenService::class)->encodeVenueOnly($venue);

        $this->get(route('guest.delivery.menu', ['token' => $token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Guest/Delivery/Menu')
                ->has('categories', 1)
                ->has('categories.0.products', 2)
                ->where('categories.0.products', fn ($products) => collect($products)->pluck('id')->sort()->values()->all()
                    === collect([$availableProduct->id, $deliveryOnlyProduct->id])->sort()->values()->all())
            );

        // Attempting to submit an order with the dine-in-only product is rejected
        $this->postJson(route('guest.delivery.orders.store', ['token' => $token]), [
            'fulfillment_type' => FulfillmentType::Pickup->value,
            'customer' => [
                'name' => 'Maria Silva',
                'phone' => '11999998888',
            ],
            'items' => [
                [
                    'product_id' => $dineInOnlyProduct->id,
                    'quantity' => 1,
                ],
            ],
            'methods' => [
                [
                    'type' => 'pix',
                    'amount' => 15.00,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
    }
}
