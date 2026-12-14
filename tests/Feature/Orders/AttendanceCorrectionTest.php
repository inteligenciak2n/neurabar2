<?php

namespace Tests\Feature\Orders;

use App\Enums\AttendanceStatus;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Events\Kitchen\OrderStatusUpdated;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\PreparationStatus;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class AttendanceCorrectionTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_attendant_can_view_correction_wizard_with_open_items_and_destinations(): void
    {
        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::SectionManager, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id, 'requires_tab' => true]);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $tab5 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '5']);
        $tab24 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '24']);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $chicken = Product::factory()->create(['category_id' => $category->id, 'name' => 'Frango à Passarinho', 'price' => 39.90]);

        $prepStatus = PreparationStatus::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Em preparo',
            'is_initial' => false,
            'is_final' => false,
            'sort_order' => 2,
        ]);

        $attendance = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'tab_id' => $tab5->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $attendance->id,
            'order_number' => 1,
            'status' => OrderStatus::InPreparation,
            'created_by' => $user->id,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $chicken->id,
            'quantity' => 1,
            'unit_price' => 39.90,
            'preparation_status_id' => $prepStatus->id,
        ]);

        $this->get(route('attendances.correct'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attendances/Correct')
                ->where('usesTabs', true)
                ->where('usesTables', true)
                ->has('openAttendances', 1)
                ->where('openAttendances.0.tab_code', '5')
                ->where('openAttendances.0.items.0.name', 'Frango à Passarinho')
                ->where('openAttendances.0.items.0.status_stage', 'in_preparation')
                ->has('tabs', 2)
                ->has('serviceLocations', 1)
            );

        $this->assertNotNull($tab24);
    }

    public function test_moving_partial_items_to_another_open_tab_preserves_preparation_status_and_splits_order(): void
    {
        Event::fake([OrderStatusUpdated::class]);

        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::SectionManager, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id, 'requires_tab' => true]);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $tab5 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '5']);
        $tab24 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '24']);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $beer = Product::factory()->create(['category_id' => $category->id, 'name' => 'Cerveja Lata', 'price' => 6.90]);
        $chicken = Product::factory()->create(['category_id' => $category->id, 'name' => 'Frango à Passarinho', 'price' => 39.90]);
        $soda = Product::factory()->create(['category_id' => $category->id, 'name' => 'Refrigerante Lata', 'price' => 5.90]);

        $prepStatus = PreparationStatus::factory()->create([
            'venue_id' => $venue->id,
            'is_initial' => false,
            'is_final' => false,
            'sort_order' => 2,
        ]);

        $att5 = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'tab_id' => $tab5->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $att24 = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'tab_id' => $tab24->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $sourceOrder = Order::factory()->create([
            'attendance_id' => $att5->id,
            'order_number' => 1,
            'status' => OrderStatus::InPreparation,
            'created_by' => $user->id,
        ]);

        $stayItem = OrderItem::factory()->create([
            'order_id' => $sourceOrder->id,
            'product_id' => $beer->id,
            'quantity' => 1,
            'unit_price' => 6.90,
        ]);

        $moveItem1 = OrderItem::factory()->create([
            'order_id' => $sourceOrder->id,
            'product_id' => $chicken->id,
            'quantity' => 1,
            'unit_price' => 39.90,
            'preparation_status_id' => $prepStatus->id,
        ]);

        $moveItem2 = OrderItem::factory()->create([
            'order_id' => $sourceOrder->id,
            'product_id' => $soda->id,
            'quantity' => 1,
            'unit_price' => 5.90,
        ]);

        $this->post(route('attendances.correct.store'), [
            'action' => 'move_to_tab',
            'item_ids' => [$moveItem1->id, $moveItem2->id],
            'target_attendance_id' => $att24->id,
            'reason' => 'lançado na comanda errada',
        ])->assertRedirect(route('attendances.index'));

        $stayItem->refresh();
        $moveItem1->refresh();
        $moveItem2->refresh();

        $this->assertSame($sourceOrder->id, $stayItem->order_id);
        $this->assertSame($att24->id, $moveItem1->order->attendance_id);
        $this->assertSame($att24->id, $moveItem2->order->attendance_id);
        $this->assertSame($prepStatus->id, $moveItem1->preparation_status_id);
        $this->assertStringContainsString('lançado na comanda errada', (string) $att24->fresh()->notes);
        Event::assertDispatched(OrderStatusUpdated::class);
    }

    public function test_moving_items_to_a_free_tab_opens_that_tab_on_the_same_table(): void
    {
        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::SectionManager, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id, 'requires_tab' => true]);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $tab5 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '5']);
        $freeTab8 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '8']);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => 14.00]);

        $att5 = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'tab_id' => $tab5->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $att5->id,
            'order_number' => 1,
            'status' => OrderStatus::Open,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 14.00,
        ]);

        $this->post(route('attendances.correct.store'), [
            'action' => 'move_to_tab',
            'item_ids' => [$item->id],
            'target_tab_id' => $freeTab8->id,
        ])->assertRedirect(route('attendances.index'));

        $newAttendance = Attendance::open()->where('tab_id', $freeTab8->id)->first();
        $this->assertNotNull($newAttendance);
        $this->assertSame($table2->id, $newAttendance->service_location_id);
        $this->assertSame($newAttendance->id, $item->fresh()->order->attendance_id);
    }

    public function test_moving_all_items_of_tab_to_free_table_relocates_tab_cleanly(): void
    {
        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::SectionManager, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id, 'requires_tab' => true]);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $table5 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 5']);
        $tab5 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '5']);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => 20.00]);

        $att = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'tab_id' => $tab5->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $att->id,
            'order_number' => 1,
            'status' => OrderStatus::InPreparation,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 20.00,
        ]);

        $this->post(route('attendances.correct.store'), [
            'action' => 'move_to_table',
            'item_ids' => [$item->id],
            'target_service_location_id' => $table5->id,
            'reason' => 'cliente mudou de mesa',
        ])->assertRedirect(route('attendances.index'));

        $this->assertSame($table5->id, $att->fresh()->service_location_id);
        $this->assertSame($att->id, $item->fresh()->order->attendance_id);
    }

    public function test_cancelling_all_items_deletes_items_and_empty_order(): void
    {
        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::SectionManager, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id]);
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => 15.00]);

        $att = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $att->id,
            'order_number' => 1,
            'status' => OrderStatus::Open,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 15.00,
        ]);

        $this->post(route('attendances.correct.store'), [
            'action' => 'cancel_items',
            'item_ids' => [$item->id],
            'reason' => 'lançado em duplicidade',
        ])->assertRedirect(route('attendances.index'));

        $this->assertNull(OrderItem::find($item->id));
        $this->assertNull(Order::find($order->id));
        $this->assertStringContainsString('lançado em duplicidade', (string) $att->fresh()->notes);
    }

    public function test_cannot_correct_items_from_another_venue(): void
    {
        $venueA = Venue::factory()->create();
        $venueB = Venue::factory()->create();
        $this->loginAs(UserRole::SectionManager, $venueA);

        $channelB = AttendanceChannel::factory()->create(['venue_id' => $venueB->id]);
        $menuB = Menu::factory()->create(['venue_id' => $venueB->id]);
        $categoryB = Category::factory()->create(['menu_id' => $menuB->id]);
        $productB = Product::factory()->create(['category_id' => $categoryB->id, 'price' => 10.00]);

        $attB = Attendance::factory()->create([
            'venue_id' => $venueB->id,
            'attendance_channel_id' => $channelB->id,
            'status' => AttendanceStatus::Open,
        ]);

        $orderB = Order::factory()->create([
            'attendance_id' => $attB->id,
            'order_number' => 1,
            'status' => OrderStatus::Open,
        ]);

        $itemB = OrderItem::factory()->create([
            'order_id' => $orderB->id,
            'product_id' => $productB->id,
            'quantity' => 1,
            'unit_price' => 10.00,
        ]);

        $this->post(route('attendances.correct.store'), [
            'action' => 'cancel_items',
            'item_ids' => [$itemB->id],
        ])->assertSessionHasErrors('item_ids');

        $this->assertNotNull(OrderItem::find($itemB->id));
    }
}
