<?php

namespace Tests\Feature\Settings;

use App\Enums\AttendanceStatus;
use App\Enums\ModuleCode;
use App\Enums\ModuleStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentItem;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Tenant\Venue;
use App\Models\Tenant\VenueModule;
use App\Services\VenueModuleCache;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class DailySummaryTest extends TestCase
{
    use RefreshAllDatabases;

    public function test_daily_summary_reconciles_closed_and_open_attendances_with_audit_logs(): void
    {
        $venue = Venue::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $user = $this->loginAs(UserRole::Owner, $venue);

        $channel = AttendanceChannel::factory()->create(['venue_id' => $venue->id]);
        $table2 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $table12 = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 12']);
        $tab5 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '5']);
        $tab24 = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '24']);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $drinks = Category::factory()->create(['menu_id' => $menu->id, 'name' => 'Bebidas']);
        $portions = Category::factory()->create(['menu_id' => $menu->id, 'name' => 'Porções']);

        $beer = Product::factory()->create(['category_id' => $drinks->id, 'name' => 'Cerveja Lata', 'price' => 10.00]);
        $chicken = Product::factory()->create(['category_id' => $portions->id, 'name' => 'Frango à Passarinho', 'price' => 40.00]);

        // Closed attendance today: items 100, cover 20, service 12, discount 10 => grand_total 122, paid 122 Pix
        $closedAtt = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table2->id,
            'tab_id' => $tab5->id,
            'status' => AttendanceStatus::Closed,
            'closed_at' => now(),
            'created_by' => $user->id,
        ]);

        $closedOrder = Order::factory()->create([
            'attendance_id' => $closedAtt->id,
            'order_number' => 1,
            'status' => OrderStatus::Delivered,
            'created_by' => $user->id,
        ]);

        OrderItem::factory()->create([
            'order_id' => $closedOrder->id,
            'product_id' => $beer->id,
            'quantity' => 2,
            'unit_price' => 10.00,
        ]);
        OrderItem::factory()->create([
            'order_id' => $closedOrder->id,
            'product_id' => $chicken->id,
            'quantity' => 2,
            'unit_price' => 40.00,
        ]);

        $payment = Payment::factory()->create([
            'attendance_id' => $closedAtt->id,
            'items_total' => 100.00,
            'cover_charge_total' => 20.00,
            'service_fee_total' => 12.00,
            'delivery_fee_total' => 0.00,
            'discount_amount' => 10.00,
            'discount_reason' => 'Cliente fiel',
            'grand_total' => 122.00,
            'change_amount' => 0.00,
            'party_size' => 2,
            'created_by' => $user->id,
        ]);

        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'method' => PaymentMethod::Pix,
            'amount' => 122.00,
        ]);

        // Open attendance today: 60.00 open on Mesa 12
        $openAtt = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'attendance_channel_id' => $channel->id,
            'service_location_id' => $table12->id,
            'tab_id' => $tab24->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $user->id,
        ]);

        $openOrder = Order::factory()->create([
            'attendance_id' => $openAtt->id,
            'order_number' => 1,
            'status' => OrderStatus::Open,
            'created_by' => $user->id,
        ]);

        OrderItem::factory()->create([
            'order_id' => $openOrder->id,
            'product_id' => $beer->id,
            'quantity' => 6,
            'unit_price' => 10.00,
        ]);

        // Cancel one item via correction flow so audit logs populate cancelled_orders
        $cancelItem = OrderItem::factory()->create([
            'order_id' => $openOrder->id,
            'product_id' => $chicken->id,
            'quantity' => 1,
            'unit_price' => 40.00,
        ]);

        $this->post(route('attendances.correct.store'), [
            'action' => 'cancel_items',
            'item_ids' => [$cancelItem->id],
            'reason' => 'Cliente desistiu',
        ])->assertRedirect();

        $this->get(route('dashboard.daily-summary'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DailySummary')
                ->where('isLocked', false)
                ->where('summary.kpis.sold_net', 182)
                ->where('summary.kpis.received_total', 122)
                ->where('summary.kpis.open_total', 60)
                ->where('summary.kpis.attendances_count', 2)
                ->where('summary.kpis.items_sold_quantity', 10)
                ->where('summary.kpis.cancelled_items_count', 1)
                ->where('summary.reconciliation.matched', true)
                ->where('summary.reconciliation.difference', 0)
                ->has('summary.sales_by_category.rows', 2)
                ->has('summary.payment_methods.rows', 1)
                ->has('summary.items_sold', 2)
                ->has('summary.cancelled_orders.rows', 1)
                ->where('summary.cancelled_orders.rows.0.reason', 'Cliente desistiu')
                ->has('summary.discounts.rows', 1)
                ->where('summary.discounts.rows.0.reason', 'Cliente fiel')
            );
    }

    public function test_daily_summary_allows_up_to_two_days_ago_and_locks_older_dates_without_paid_plan(): void
    {
        $venue = Venue::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $this->loginAs(UserRole::Owner, $venue);

        // Ensure financial_dashboard module is NOT active (simulating free/basic tier)
        VenueModule::query()
            ->where('venue_id', $venue->id)
            ->where('module_code', ModuleCode::FinancialDashboard->value)
            ->delete();
        VenueModuleCache::forget($venue);

        $today = Carbon::now('America/Sao_Paulo')->startOfDay();
        $twoDaysAgo = $today->copy()->subDays(2)->toDateString();
        $threeDaysAgo = $today->copy()->subDays(3)->toDateString();

        // 2 days ago -> allowed
        $this->get(route('dashboard.daily-summary', ['date' => $twoDaysAgo]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DailySummary')
                ->where('isLocked', false)
                ->where('daysAgo', 2)
                ->has('summary.kpis')
            );

        // 3 days ago -> locked with upgrade prompt and NO leaked summary data
        $this->get(route('dashboard.daily-summary', ['date' => $threeDaysAgo]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DailySummary')
                ->where('isLocked', true)
                ->where('daysAgo', 3)
                ->where('summary', null)
            );
    }

    public function test_daily_summary_unlocks_older_dates_when_venue_has_paid_financial_module(): void
    {
        $venue = Venue::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $this->loginAs(UserRole::Owner, $venue);

        VenueModule::updateOrCreate(
            ['venue_id' => $venue->id, 'module_code' => ModuleCode::FinancialDashboard->value],
            ['status' => ModuleStatus::Active, 'started_at' => now(), 'ended_at' => null],
        );
        VenueModuleCache::forget($venue);

        $tenDaysAgo = Carbon::now('America/Sao_Paulo')->startOfDay()->subDays(10)->toDateString();

        $this->get(route('dashboard.daily-summary', ['date' => $tenDaysAgo]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/DailySummary')
                ->where('hasFullHistoryAccess', true)
                ->where('isLocked', false)
                ->has('summary.kpis')
            );
    }
}
