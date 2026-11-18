<?php

namespace Tests\Feature\Orders;

use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\PreparationStatus;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class OrderItemActionsTest extends TestCase
{
    use RefreshAllDatabases;

    private function createOpenItem(Venue $venue): OrderItem
    {
        VenueSettings::factory()->create(['venue_id' => $venue->id]);

        $attendance = Attendance::factory()->open()->create(['venue_id' => $venue->id]);
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id]);
        $order = Order::factory()->create(['attendance_id' => $attendance->id]);

        return OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 20.00,
            'ready_at' => null,
        ]);
    }

    public function test_item_can_be_marked_ready(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $item = $this->createOpenItem($venue);
        $ready = PreparationStatus::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Pronto',
            'is_final' => true,
        ]);

        $this->put(route('orders.items.ready', $item->id))
            ->assertRedirect();

        $item->refresh();
        $this->assertEquals($ready->id, $item->preparation_status_id);
        $this->assertNotNull($item->ready_at);
    }

    public function test_item_can_be_deleted_from_an_open_attendance(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $item = $this->createOpenItem($venue);
        $orderId = $item->order_id;

        $this->delete(route('orders.items.destroy', $item->id))
            ->assertRedirect();

        $this->assertDatabaseMissing('order_items', ['id' => $item->id]);
        $this->assertDatabaseMissing('orders', ['id' => $orderId]);
    }

    public function test_item_from_another_venue_cannot_be_deleted(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $otherVenue = Venue::factory()->create();
        $item = $this->createOpenItem($otherVenue);

        $this->delete(route('orders.items.destroy', $item->id))
            ->assertSessionHasErrors('item');

        $this->assertDatabaseHas('order_items', ['id' => $item->id]);
    }
}
