<?php

namespace Tests\Feature\Settings;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceRequestType;
use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Orders\ServiceRequest;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentItem;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\KitchenStation;
use App\Models\Settings\PreparationStatus;
use App\Models\Settings\ServiceLocation;
use App\Models\Tenant\Venue;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_dashboard_renders_correct_component(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->component('Dashboard')
                    ->has('open_attendances_count')
                    ->has('items_in_preparation')
                    ->has('todays_revenue')
                    ->has('attendances_list')
                    ->has('stations_summary')
            );
    }

    public function test_open_attendances_count_returns_only_current_tenant(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        Attendance::factory()->open()->create(['venue_id' => $venue->id]);
        Attendance::factory()->open()->create(['venue_id' => $venue->id]);

        // Another venue
        $otherVenue = Venue::factory()->create();
        Attendance::factory()->open()->create(['venue_id' => $otherVenue->id]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->where('open_attendances_count', 2)
            );
    }

    public function test_todays_revenue_does_not_include_old_payments(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $todayAttendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);
        Payment::factory()->create([
            'attendance_id' => $todayAttendance->id,
            'grand_total' => 100.00,
            'created_at' => now(),
        ]);

        $oldAttendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);
        Payment::factory()->create([
            'attendance_id' => $oldAttendance->id,
            'grand_total' => 200.00,
            'created_at' => now()->subDays(2),
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->where('todays_revenue', fn ($v) => $v == 100)
            );
    }

    public function test_todays_revenue_does_not_include_other_tenant_payments(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);
        Payment::factory()->create([
            'attendance_id' => $attendance->id,
            'grand_total' => 50.00,
            'created_at' => now(),
        ]);

        $otherVenue = Venue::factory()->create();
        $otherAttendance = Attendance::factory()->closed()->create(['venue_id' => $otherVenue->id]);
        Payment::factory()->create([
            'attendance_id' => $otherAttendance->id,
            'grand_total' => 500.00,
            'created_at' => now(),
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->where('todays_revenue', fn ($v) => $v == 50)
            );
    }

    public function test_attendances_list_shows_only_open_attendances(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        Attendance::factory()->open()->create(['venue_id' => $venue->id]);
        Attendance::factory()->closed()->create(['venue_id' => $venue->id]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->count('attendances_list', 1)
            );
    }

    public function test_control_panel_returns_reconciled_money_live_queues_tables_team_alerts_and_hourly_sales(): void
    {
        $venue = Venue::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $user = $this->loginAs(UserRole::Owner, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id]);
        $table1 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 1']);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $table3 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 3']);

        $kitchen = KitchenStation::factory()->create(['venue_id' => $venue->id, 'name' => 'Cozinha', 'active' => true]);
        $menu = Menu::factory()->create(['venue_id' => $venue->id, 'active' => true]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $dish = Product::factory()->create([
            'category_id' => $category->id,
            'kitchen_station_id' => $kitchen->id,
            'name' => 'Frango',
            'price' => 40.00,
            'active' => true,
        ]);

        $readyStatus = PreparationStatus::factory()->create([
            'venue_id' => $venue->id,
            'is_final' => true,
            'is_initial' => false,
            'sort_order' => 3,
        ]);

        // Closed attendance today: R$ 200 received
        $closedToday = Attendance::factory()->closed()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'closed_at' => now(),
            'created_by' => $user->id,
        ]);
        $paymentToday = Payment::factory()->create([
            'attendance_id' => $closedToday->id,
            'grand_total' => 200.00,
            'change_amount' => 0,
            'created_at' => now(),
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $paymentToday->id,
            'method' => PaymentMethod::Pix,
            'amount' => 200.00,
        ]);

        // Closed attendance same weekday last week: R$ 100
        $closedLastWeek = Attendance::factory()->closed()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'closed_at' => now()->subWeek(),
            'created_by' => $user->id,
        ]);
        $paymentLastWeek = Payment::factory()->create([
            'attendance_id' => $closedLastWeek->id,
            'grand_total' => 100.00,
            'change_amount' => 0,
            'created_at' => now()->subWeek(),
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $paymentLastWeek->id,
            'method' => PaymentMethod::Pix,
            'amount' => 100.00,
        ]);

        // Open attendance on Mesa 2 with 1 ready-undelivered order (waiting 6 min) + 1 preparing order (waiting 18 min)
        $openTable2 = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'created_by' => $user->id,
        ]);

        $readyOrder = Order::factory()->create([
            'attendance_id' => $openTable2->id,
            'order_number' => 15,
            'status' => OrderStatus::Ready,
            'created_at' => now()->subMinutes(10),
        ]);
        OrderItem::factory()->create([
            'order_id' => $readyOrder->id,
            'product_id' => $dish->id,
            'quantity' => 1,
            'unit_price' => 40.00,
            'preparation_status_id' => $readyStatus->id,
            'ready_at' => now()->subMinutes(6),
        ]);

        $overdueOrder = Order::factory()->create([
            'attendance_id' => $openTable2->id,
            'order_number' => 14,
            'status' => OrderStatus::InPreparation,
            'created_at' => now()->subMinutes(18),
        ]);
        OrderItem::factory()->create([
            'order_id' => $overdueOrder->id,
            'product_id' => $dish->id,
            'quantity' => 1,
            'unit_price' => 40.00,
            'ready_at' => null,
        ]);

        // Open attendance on Mesa 1 with a waiter call
        $openTable1 = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table1->id,
            'created_by' => $user->id,
        ]);
        ServiceRequest::create([
            'venue_id' => $venue->id,
            'service_location_id' => $table1->id,
            'attendance_id' => $openTable1->id,
            'type' => ServiceRequestType::CallToOrder,
            'status' => 'pending',
            'created_at' => now()->subMinutes(3),
        ]);

        // Sold today = 200 (received) + 80 (open on Mesa 2) = 280
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->where('control_panel.money.received_today', 200)
                ->where('control_panel.money.receivable_today', 80)
                ->where('control_panel.money.sold_today', 280)
                ->missing('control_panel.money.comparison_percent')
                ->where('control_panel.now.ready_undelivered.count', 1)
                ->where('control_panel.now.ready_undelivered.oldest_order_number', 15)
                ->where('control_panel.now.waiter_calls.count', 1)
                ->where('control_panel.tables.occupied_count', 2)
                ->where('control_panel.tables.total_count', 3)
                ->has('control_panel.alerts', 3)
                ->has('control_panel.team.members', 1)
                ->where('control_panel.prep_stations.active_count', 1)
                ->where('control_panel.prep_stations.stations.0.name', 'Cozinha')
                ->where('control_panel.prep_stations.stations.0.pending_orders', 1)
                ->has('control_panel.sales_by_hour')
            );

        $this->assertNotNull($table3);
    }
}
