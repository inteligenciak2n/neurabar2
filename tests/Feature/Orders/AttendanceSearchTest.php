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
use App\Models\Settings\KitchenStation;
use App\Models\Settings\PreparationStatus;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Tenant\Venue;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class AttendanceSearchTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_attendant_can_view_search_page_with_tabs_tables_and_orders(): void
    {
        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::Attendant, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id, 'requires_tab' => true]);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $table7 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 7']);
        $tab24 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '24']);
        $tab99 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '99']);

        $barStation = KitchenStation::factory()->create(['venue_id' => $venue->id, 'name' => 'Bar']);
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $beer = Product::factory()->create([
            'category_id' => $category->id,
            'name' => 'Cerveja Lata',
            'price' => 9.31,
            'kitchen_station_id' => $barStation->id,
        ]);

        $readyStatus = PreparationStatus::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Pronto',
            'is_final' => true,
            'is_initial' => false,
            'sort_order' => 3,
        ]);

        $openAttendance = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'tab_id' => $tab24->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        // Closed history for the same tab code
        Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table7->id,
            'tab_id' => $tab24->id,
            'status' => AttendanceStatus::Closed,
            'closed_at' => now()->subDay(),
            'created_by' => $user->id,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $openAttendance->id,
            'order_number' => 15,
            'status' => OrderStatus::Ready,
            'created_by' => $user->id,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $beer->id,
            'quantity' => 2,
            'unit_price' => 9.31,
            'preparation_status_id' => $readyStatus->id,
            'ready_at' => now()->subMinutes(6),
        ]);

        $this->get(route('attendances.search'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attendances/Search')
                ->has('openAttendances', 1)
                ->where('openAttendances.0.tab_code', '24')
                ->where('openAttendances.0.service_location_name', 'Mesa 2')
                ->where('openAttendances.0.items_count', 2)
                ->where('openAttendances.0.consumption_total', 18.62)
                ->has('recentClosedAttendances', 1)
                ->where('recentClosedAttendances.0.tab_code', '24')
                ->where('recentClosedAttendances.0.service_location_name', 'Mesa 7')
                ->has('tabs', 2)
                ->has('serviceLocations', 2)
                ->has('orders', 1)
                ->where('orders.0.order_number', 15)
                ->where('orders.0.station_name', 'Bar')
                ->where('orders.0.status_stage', 'ready')
                ->where('orders.0.items.0.name', 'Cerveja Lata')
            );

        $this->assertNotNull($tab99);
    }

    public function test_attendant_can_mark_ready_order_as_delivered_from_search(): void
    {
        Event::fake([OrderStatusUpdated::class]);

        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::Attendant, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id]);
        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id]);
        $finalStatus = PreparationStatus::factory()->create([
            'venue_id' => $venue->id,
            'is_final' => true,
            'is_initial' => false,
            'sort_order' => 3,
        ]);

        $attendance = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $attendance->id,
            'order_number' => 15,
            'status' => OrderStatus::Ready,
            'created_by' => $user->id,
        ]);

        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10,
            'ready_at' => null,
        ]);

        $this->from(route('attendances.search'))
            ->put(route('attendances.search.deliver-order', $order))
            ->assertRedirect(route('attendances.search'));

        $order->refresh();
        $item->refresh();

        $this->assertSame(OrderStatus::Delivered, $order->status);
        $this->assertNotNull($order->delivered_at);
        $this->assertNotNull($item->ready_at);
        $this->assertSame($finalStatus->id, $item->preparation_status_id);
        Event::assertDispatched(OrderStatusUpdated::class);
    }

    public function test_attendant_can_nudge_kitchen_for_order_in_preparation(): void
    {
        Event::fake([OrderStatusUpdated::class]);

        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::Attendant, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id]);
        $attendance = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $order = Order::factory()->create([
            'attendance_id' => $attendance->id,
            'order_number' => 14,
            'status' => OrderStatus::InPreparation,
            'created_by' => $user->id,
        ]);

        $this->from(route('attendances.search'))
            ->post(route('attendances.search.nudge-order', $order))
            ->assertRedirect(route('attendances.search'));

        $order->refresh();
        $this->assertNotNull($order->nudged_at);
        Event::assertDispatched(OrderStatusUpdated::class);
    }

    public function test_cannot_deliver_or_nudge_order_from_another_venue(): void
    {
        $venueA = Venue::factory()->create();
        $venueB = Venue::factory()->create();
        $this->loginAs(UserRole::Attendant, $venueA);

        $channelB = AttendanceChannel::factory()->create(['venue_id' => $venueB->id]);
        $attendanceB = Attendance::factory()->create([
            'venue_id' => $venueB->id,
            'attendance_channel_id' => $channelB->id,
            'status' => AttendanceStatus::Open,
        ]);

        $orderB = Order::factory()->create([
            'attendance_id' => $attendanceB->id,
            'status' => OrderStatus::Ready,
        ]);

        $this->put(route('attendances.search.deliver-order', $orderB))->assertNotFound();
        $this->post(route('attendances.search.nudge-order', $orderB))->assertNotFound();
    }

    public function test_changing_table_with_stay_returns_back_to_search(): void
    {
        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::Attendant, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id]);
        $table1 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 1']);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);

        $attendance = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table1->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $this->from(route('attendances.search'))
            ->put(route('attendances.update', $attendance), [
                'service_location_id' => $table2->id,
                'stay' => true,
            ])
            ->assertRedirect(route('attendances.search'));

        $this->assertSame($table2->id, $attendance->fresh()->service_location_id);
    }

    public function test_index_and_search_adapt_flags_based_on_venue_tabs_and_tables(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Attendant, $venue);

        // Counter-only venue: neither tabs nor tables
        AttendanceChannel::factory()->create([
            'venue_id' => $venue->id,
            'requires_tab' => false,
            'uses_service_location' => false,
        ]);

        $this->get(route('attendances.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('usesTabs', false)
                ->where('usesTables', false)
            );

        $this->get(route('attendances.search'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('usesTabs', false)
                ->where('usesTables', false)
                ->where('initialTab', 'order')
            );

        // Add tabs only (no tables)
        Tab::factory()->create(['venue_id' => $venue->id, 'code' => '10']);

        $this->get(route('attendances.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('usesTabs', true)
                ->where('usesTables', false)
            );

        // Add tables too
        ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 1']);

        $this->get(route('attendances.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('usesTabs', true)
                ->where('usesTables', true)
            );
    }
}
