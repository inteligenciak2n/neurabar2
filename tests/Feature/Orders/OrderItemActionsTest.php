<?php

namespace Tests\Feature\Orders;

use App\Enums\UserRole;
use App\Events\Kitchen\OrderItemsCancelled;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentItem;
use App\Models\Settings\PreparationStatus;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\Event;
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

    public function test_attendant_cannot_delete_items_or_open_corrections(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Attendant, $venue);

        $item = $this->createOpenItem($venue);

        $this->delete(route('orders.items.destroy', $item->id))->assertForbidden();
        $this->get(route('attendances.correct'))->assertForbidden();
        $this->post(route('attendances.correct.store'), [
            'action' => 'cancel_items',
            'item_ids' => [$item->id],
        ])->assertForbidden();

        $this->assertDatabaseHas('order_items', ['id' => $item->id]);
    }

    public function test_deleting_an_item_notifies_the_kitchen(): void
    {
        Event::fake([OrderItemsCancelled::class]);

        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::SectionManager, $venue);

        $item = $this->createOpenItem($venue);
        $orderId = $item->order_id;

        $this->delete(route('orders.items.destroy', $item->id))->assertRedirect();

        Event::assertDispatched(
            OrderItemsCancelled::class,
            fn (OrderItemsCancelled $event): bool => $event->orderId === (string) $orderId && $event->venueId === $venue->id,
        );
    }

    public function test_item_cannot_be_deleted_when_amount_paid_exceeds_the_new_total(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $item = $this->createOpenItem($venue);
        $attendance = $item->order->attendance;

        $payment = Payment::factory()->create([
            'attendance_id' => $attendance->id,
            'items_total' => 20.00,
            'cover_charge_total' => 0,
            'service_fee_total' => 0,
            'grand_total' => 20.00,
            'apply_cover' => false,
            'apply_service_fee' => false,
        ]);
        PaymentItem::factory()->create(['payment_id' => $payment->id, 'method' => 'pix', 'amount' => 15.00]);

        $this->delete(route('orders.items.destroy', $item->id))->assertSessionHasErrors('item');

        $this->assertDatabaseHas('order_items', ['id' => $item->id]);
    }

    public function test_correction_cancel_is_blocked_when_amount_paid_exceeds_the_new_total(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $item = $this->createOpenItem($venue);
        $attendance = $item->order->attendance;

        $payment = Payment::factory()->create([
            'attendance_id' => $attendance->id,
            'items_total' => 20.00,
            'cover_charge_total' => 0,
            'service_fee_total' => 0,
            'grand_total' => 20.00,
            'apply_cover' => false,
            'apply_service_fee' => false,
        ]);
        PaymentItem::factory()->create(['payment_id' => $payment->id, 'method' => 'pix', 'amount' => 15.00]);

        $this->post(route('attendances.correct.store'), [
            'action' => 'cancel_items',
            'item_ids' => [$item->id],
        ])->assertSessionHasErrors('item_ids');

        $this->assertDatabaseHas('order_items', ['id' => $item->id]);
    }

    public function test_item_can_be_deleted_when_paid_amount_is_still_covered(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $item = $this->createOpenItem($venue);
        $order = $item->order;
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $item->product_id,
            'quantity' => 1,
            'unit_price' => 20.00,
        ]);

        $payment = Payment::factory()->create([
            'attendance_id' => $order->attendance_id,
            'items_total' => 40.00,
            'cover_charge_total' => 0,
            'service_fee_total' => 0,
            'grand_total' => 40.00,
            'apply_cover' => false,
            'apply_service_fee' => false,
        ]);
        PaymentItem::factory()->create(['payment_id' => $payment->id, 'method' => 'pix', 'amount' => 15.00]);

        $this->delete(route('orders.items.destroy', $item->id))->assertRedirect();

        $this->assertDatabaseMissing('order_items', ['id' => $item->id]);
    }

    public function test_moving_items_to_the_same_attendance_is_rejected(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $item = $this->createOpenItem($venue);

        $this->post(route('attendances.correct.store'), [
            'action' => 'move_to_tab',
            'item_ids' => [$item->id],
            'target_attendance_id' => $item->order->attendance_id,
        ])->assertSessionHasErrors('item_ids');

        $this->assertDatabaseCount('attendance_audit_logs', 0);
    }
}
