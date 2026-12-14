<?php

namespace Tests\Feature\Payment;

use App\Enums\AttendanceStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Menu\Category;
use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Payment\Payment;
use App\Models\Payment\TableCreditEntry;
use App\Models\Settings\CoverChargeOption;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\Settings\VenueSettings;
use App\Models\Tenant\Venue;
use App\Services\Payment\PaymentService;
use App\Services\Payment\TableCreditService;
use Tests\RefreshAllDatabases;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshAllDatabases;

    private function createAttendanceWithItems(Venue $venue, float $itemPrice = 50.00, int $partySize = 2): Attendance
    {
        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 10.00,
            'service_fee_percent' => 10.00,
        ]);

        $attendance = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'party_size' => $partySize,
        ]);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => $itemPrice]);
        $order = Order::factory()->create(['attendance_id' => $attendance->id]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => $itemPrice,
        ]);

        return $attendance;
    }

    public function test_calculate_total_applies_cover_charge_and_service_fee(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        /** @var PaymentService $service */
        $service = app(PaymentService::class);
        $totals = $service->calculateTotal($attendance);

        // items_total = 100, cover = 10*2 = 20, subtotal = 120, fee = 12, grand = 132
        $this->assertEquals(100.00, $totals['items_total']);
        $this->assertEquals(20.00, $totals['cover_charge_total']);
        $this->assertEquals(12.00, $totals['service_fee_total']);
        $this->assertEquals(132.00, $totals['grand_total']);
    }

    public function test_cover_charge_is_zero_when_party_size_is_null(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        VenueSettings::factory()->create([
            'venue_id' => $venue->id,
            'cover_charge' => 10.00,
            'service_fee_percent' => 10.00,
        ]);

        $attendance = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'party_size' => null,
        ]);

        $menu = Menu::factory()->create(['venue_id' => $venue->id]);
        $category = Category::factory()->create(['menu_id' => $menu->id]);
        $product = Product::factory()->create(['category_id' => $category->id, 'price' => 100.00]);
        $order = Order::factory()->create(['attendance_id' => $attendance->id]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'unit_price' => 100.00,
            'quantity' => 1,
        ]);

        /** @var PaymentService $service */
        $service = app(PaymentService::class);
        $totals = $service->calculateTotal($attendance);

        $this->assertEquals(0.00, $totals['cover_charge_total']);
    }

    public function test_split_total_rounds_to_two_decimal_places(): void
    {
        /** @var PaymentService $service */
        $service = app(PaymentService::class);

        $result = $service->splitTotal(100.00, 3);
        $this->assertEquals(33.33, $result);
    }

    public function test_register_payment_creates_payment_and_closes_attendance(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        // grand_total = 132.00
        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'methods' => [
                ['type' => 'cash', 'amount' => 132.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payments', ['attendance_id' => $attendance->id]);
        $this->assertDatabaseHas('payment_items', ['method' => 'cash', 'amount' => 132.00]);
        $this->assertDatabaseHas('attendances', ['id' => $attendance->id, 'status' => 'closed']);
    }

    public function test_partial_payment_is_registered_without_closing_attendance(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'methods' => [
                ['type' => 'cash', 'amount' => 100.00],
            ],
        ])->assertRedirect(route('payment.show', $attendance->id));

        $this->assertDatabaseHas('payments', [
            'attendance_id' => $attendance->id,
            'grand_total' => 132.00,
        ]);
        $this->assertDatabaseHas('payment_items', ['method' => 'cash', 'amount' => 100.00]);
        $this->assertDatabaseHas('attendances', ['id' => $attendance->id, 'status' => 'open']);
    }

    public function test_remaining_payment_closes_attendance(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'methods' => [
                ['type' => 'pix', 'amount' => 100.00],
            ],
        ])->assertRedirect(route('payment.show', $attendance->id));

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'methods' => [
                ['type' => 'credit_card', 'amount' => 32.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payment_items', ['method' => 'pix', 'amount' => 100.00]);
        $this->assertDatabaseHas('payment_items', ['method' => 'credit_card', 'amount' => 32.00]);
        $this->assertDatabaseHas('attendances', ['id' => $attendance->id, 'status' => 'closed']);
    }

    public function test_methods_sum_cannot_exceed_remaining_amount(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'methods' => [
                ['type' => 'cash', 'amount' => 150.00],
            ],
        ])->assertSessionHasErrors('methods');
    }

    public function test_payment_for_closed_attendance_returns_validation_error(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        VenueSettings::factory()->create(['venue_id' => $venue->id]);
        $attendance = Attendance::factory()->closed()->create(['venue_id' => $venue->id]);

        $this->post(route('payment.store', $attendance->id), [
            'methods' => [['type' => 'cash', 'amount' => 10.00]],
        ])->assertSessionHasErrors('attendance');
    }

    public function test_duplicate_payment_returns_validation_error(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);
        $payment = Payment::factory()->create([
            'attendance_id' => $attendance->id,
            'grand_total' => 132.00,
        ]);
        $payment->paymentItems()->create([
            'method' => 'cash',
            'amount' => 132.00,
        ]);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'methods' => [['type' => 'cash', 'amount' => 132.00]],
        ])->assertSessionHasErrors('attendance');
    }

    public function test_payment_show_page_renders_with_totals(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 50.00, 1);

        $this->get(route('payment.show', $attendance->id))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->component('Payment/Index')
                    ->has('totals')
                    ->has('paymentMethods')
                    ->has('tableAttendances')
                    ->where('pendingItemsCount', 1)
                    ->where('registeredPayment', null)
            );
    }

    public function test_payment_show_page_includes_registered_partial_payment(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'methods' => [
                ['type' => 'pix', 'amount' => 50.00],
            ],
        ])->assertRedirect(route('payment.show', $attendance->id));

        $this->get(route('payment.show', $attendance->id))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->component('Payment/Index')
                    ->where('registeredPayment.paid_amount', 50)
                    ->where('registeredPayment.remaining_amount', 82)
                    ->has('registeredPayment.items', 1)
            );
    }

    public function test_payment_show_page_returns_cover_charge_and_service_fee_props(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 50.00, 2);

        $this->get(route('payment.show', $attendance->id))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->component('Payment/Index')
                    ->where('coverChargePerPerson', 10)
                    ->where('serviceFeePercent', 10)
            );
    }

    public function test_party_size_from_request_overrides_attendance_party_size(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        // Attendance has party_size = 1, but payment is submitted with party_size = 3
        $attendance = $this->createAttendanceWithItems($venue, 100.00, 1);

        // With party_size 3: items=100, cover=30 (10*3), subtotal=130, fee=13, grand=143
        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 3,
            'methods' => [
                ['type' => 'cash', 'amount' => 143.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payments', ['attendance_id' => $attendance->id, 'party_size' => 3, 'grand_total' => 143.00]);
    }

    public function test_calculate_total_uses_cover_charge_options_when_quantities_are_given(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);
        $man = CoverChargeOption::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Homem',
            'amount' => 50.00,
        ]);
        $child = CoverChargeOption::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Criança',
            'amount' => 0,
        ]);

        /** @var PaymentService $service */
        $service = app(PaymentService::class);
        $totals = $service->calculateTotal($attendance, 2, 0.0, [
            ['id' => $man->id, 'quantity' => 2],
            ['id' => $child->id, 'quantity' => 1],
        ]);

        $this->assertEquals(100.00, $totals['items_total']);
        $this->assertEquals(120.00, $totals['cover_charge_total']);
        $this->assertEquals(22.00, $totals['service_fee_total']);
        $this->assertEquals(242.00, $totals['grand_total']);
    }

    public function test_payment_show_excludes_cover_charge_options_without_amount(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 68.70, 2);
        VenueSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->update(['cover_charge' => 5.00]);

        CoverChargeOption::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Homem',
            'amount' => 0.00,
        ]);
        $buffet = CoverChargeOption::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Buffet',
            'amount' => 59.90,
        ]);

        $this->get(route('payment.show', $attendance->id))
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page->component('Payment/Index')
                    ->where('coverChargePerPerson', 5)
                    ->has('coverChargeOptions', 1)
                    ->where('coverChargeOptions.0.id', $buffet->id)
                    ->where('coverChargeOptions.0.name', 'Buffet')
            );
    }

    public function test_cover_charge_from_settings_is_added_on_top_of_category_options(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 68.70, 1);
        VenueSettings::withoutGlobalScopes()->where('venue_id', $venue->id)->update(['cover_charge' => 5.00]);
        $buffet = CoverChargeOption::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Homem',
            'amount' => 59.90,
        ]);

        /** @var PaymentService $service */
        $service = app(PaymentService::class);
        $totals = $service->calculateTotal($attendance, 1, 0.0, [
            ['id' => $buffet->id, 'quantity' => 1],
        ]);

        $this->assertEquals(68.70, $totals['items_total']);
        $this->assertEquals(64.90, $totals['cover_charge_total']);
        $this->assertEquals(13.36, $totals['service_fee_total']);
        $this->assertEquals(146.96, $totals['grand_total']);
    }

    public function test_register_payment_applies_cover_charge_option_quantities(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 1);
        $man = CoverChargeOption::factory()->create([
            'venue_id' => $venue->id,
            'name' => 'Homem',
            'amount' => 40.00,
        ]);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'cover_quantities' => [
                ['id' => $man->id, 'quantity' => 2],
            ],
            'methods' => [
                ['type' => 'cash', 'amount' => 220.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payments', [
            'attendance_id' => $attendance->id,
            'cover_charge_total' => 100.00,
            'grand_total' => 220.00,
            'party_size' => 2,
        ]);
    }

    public function test_cover_and_service_fee_can_be_disabled(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        $this->post(route('payment.store', $attendance->id), [
            'party_size' => 2,
            'apply_cover' => false,
            'apply_service_fee' => false,
            'methods' => [
                ['type' => 'cash', 'amount' => 100.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payments', [
            'attendance_id' => $attendance->id,
            'cover_charge_total' => 0.00,
            'service_fee_total' => 0.00,
            'grand_total' => 100.00,
            'apply_cover' => false,
            'apply_service_fee' => false,
        ]);
    }

    public function test_calculate_total_honors_cover_and_service_fee_flags(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 100.00, 2);

        /** @var PaymentService $service */
        $service = app(PaymentService::class);
        $totals = $service->calculateTotal($attendance, 2, 0.0, [], false, false);

        $this->assertEquals(100.00, $totals['items_total']);
        $this->assertEquals(0.00, $totals['cover_charge_total']);
        $this->assertEquals(0.00, $totals['service_fee_total']);
        $this->assertEquals(100.00, $totals['grand_total']);
    }

    public function test_payment_includes_all_items_from_the_same_table(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $location = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 2']);
        $tabA = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '6']);
        $tabB = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '10']);

        $primary = $this->createAttendanceWithItems($venue, 100.00, 2);
        $primary->update([
            'service_location_id' => $location->id,
            'tab_id' => $tabA->id,
        ]);

        $companion = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'service_location_id' => $location->id,
            'tab_id' => $tabB->id,
            'party_size' => 1,
        ]);
        $product = Product::factory()->create(['price' => 50.00]);
        $order = Order::factory()->create(['attendance_id' => $companion->id]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 50.00,
        ]);

        $this->get(route('payment.show', $primary->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Payment/Index')
                ->where('totals.items_total', 150)
                ->where('pendingItemsCount', 2)
                ->has('tableAttendances', 2)
            );

        // items 150 + cover 20 + fee 17 = 187
        $this->post(route('payment.store', $primary->id), [
            'party_size' => 2,
            'methods' => [
                ['type' => 'cash', 'amount' => 187.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payments', [
            'attendance_id' => $primary->id,
            'items_total' => 150.00,
            'grand_total' => 187.00,
        ]);
        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
    }

    public function test_tab_scope_closes_only_the_paid_attendance_and_keeps_the_table_open(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        $this->post(route('payment.store', $companion->id), [
            'scope' => 'tab',
            'return_attendance_id' => $primary->id,
            'party_size' => 1,
            'methods' => [
                ['type' => 'credit_card', 'amount' => 66.00],
            ],
        ])->assertRedirect(route('payment.show', ['attendance' => $primary->id, 'mode' => 'tab']));

        $this->assertDatabaseHas('payments', [
            'attendance_id' => $companion->id,
            'items_total' => 50.00,
            'grand_total' => 66.00,
        ]);
        $this->assertDatabaseMissing('payments', ['attendance_id' => $primary->id]);
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);

        $this->get(route('payment.show', $primary->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Payment/Index')
                ->where('totals.items_total', 100)
                ->has('tableAttendances', 2)
            );

        $this->post(route('payment.store', $primary->id), [
            'scope' => 'table',
            'party_size' => 2,
            'methods' => [
                ['type' => 'cash', 'amount' => 132.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payments', [
            'attendance_id' => $primary->id,
            'items_total' => 100.00,
            'grand_total' => 132.00,
        ]);
        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
    }

    public function test_overpayment_at_a_table_becomes_credit_that_any_tab_can_use(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        $this->post(route('payment.store', $companion->id), [
            'scope' => 'tab',
            'return_attendance_id' => $primary->id,
            'party_size' => 1,
            'methods' => [
                ['type' => 'pix', 'amount' => 50.00],
                ['type' => 'cash', 'amount' => 26.00],
            ],
        ])->assertRedirect(route('payment.show', ['attendance' => $primary->id, 'mode' => 'tab']));

        $this->assertDatabaseHas('table_credit_entries', [
            'service_location_id' => $companion->service_location_id,
            'attendance_id' => $companion->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
            'amount' => 10.00,
        ]);
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);

        $this->get(route('payment.show', $primary->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Payment/Index')
                ->where('tableCreditBalance', 10)
                ->where('canIssueTableCredit', true)
            );

        $this->post(route('payment.store', $primary->id), [
            'scope' => 'tab',
            'party_size' => 2,
            'methods' => [
                ['type' => 'table_credit', 'amount' => 10.00],
                ['type' => 'cash', 'amount' => 122.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('table_credit_entries', [
            'attendance_id' => $primary->id,
            'type' => TableCreditEntry::TYPE_CONSUMED,
            'amount' => 10.00,
        ]);
        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseMissing('table_credit_entries', [
            'attendance_id' => $primary->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
        ]);
    }

    public function test_table_credit_cannot_exceed_available_balance(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        $this->post(route('payment.store', $companion->id), [
            'scope' => 'tab',
            'return_attendance_id' => $primary->id,
            'party_size' => 1,
            'methods' => [
                ['type' => 'pix', 'amount' => 76.00],
            ],
        ])->assertRedirect();

        $this->post(route('payment.store', $primary->id), [
            'scope' => 'tab',
            'party_size' => 2,
            'methods' => [
                ['type' => 'table_credit', 'amount' => 20.00],
                ['type' => 'cash', 'amount' => 112.00],
            ],
        ])->assertSessionHasErrors('methods');

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);
    }

    public function test_partial_table_payment_can_be_used_as_shared_balance_to_settle_a_tab_and_reduces_remaining_table_balance(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // Whole table: items 150 + cover 20 (2 people) + 10% (17) = 187.00; partial Pix = 150.00
        $this->post(route('payment.store', $primary->id), [
            'scope' => 'table',
            'party_size' => 2,
            'methods' => [
                ['type' => 'pix', 'amount' => 150.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'open']);

        // Settle companion tab (items 50 + cover 10 + 10% = 66.00) using shared partial balance
        $this->post(route('payment.store', $companion->id), [
            'scope' => 'tab',
            'return_attendance_id' => $primary->id,
            'party_size' => 1,
            'methods' => [
                ['type' => 'table_credit', 'amount' => 66.00],
            ],
        ])->assertRedirect(route('payment.show', ['attendance' => $primary->id, 'mode' => 'tab']));

        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);
        $this->assertSame(66.0, $companion->fresh()->payment->paidAmount());
        $this->assertSame(84.0, $primary->fresh()->payment->paidAmount());

        // Settle remaining primary tab (items 100 + cover 10 + 10% = 121.00; 84.00 already paid => 37.00 remaining)
        $this->post(route('payment.store', $primary->id), [
            'scope' => 'tab',
            'party_size' => 1,
            'methods' => [
                ['type' => 'cash', 'amount' => 37.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertSame(121.0, $primary->fresh()->payment->paidAmount());
        $this->assertSame(187.0, round($companion->fresh()->payment->paidAmount() + $primary->fresh()->payment->paidAmount(), 2));
    }

    public function test_attendance_can_be_closed_without_new_methods_when_existing_partial_payment_covers_reduced_total(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // Partial table payment of 150.00 against 187.00
        $this->post(route('payment.store', $primary->id), [
            'scope' => 'table',
            'party_size' => 2,
            'methods' => [
                ['type' => 'pix', 'amount' => 150.00],
            ],
        ])->assertRedirect();

        // Companion closes independently by tab, dropping primary's remaining bill to 132.00 (< 150.00 already paid)
        $this->post(route('payment.store', $companion->id), [
            'scope' => 'tab',
            'return_attendance_id' => $primary->id,
            'party_size' => 1,
            'methods' => [
                ['type' => 'pix', 'amount' => 66.00],
            ],
        ])->assertRedirect();

        // Closing primary without new methods must succeed instead of deadlocking
        $this->post(route('payment.store', $primary->id), [
            'scope' => 'table',
            'party_size' => 2,
            'methods' => [],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $primary->id,
            'items_total' => 100.00,
            'grand_total' => 132.00,
            'change_amount' => 18.00,
        ]);
        $this->assertDatabaseMissing('table_credit_entries', [
            'attendance_id' => $primary->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
        ]);
    }

    public function test_overpayment_when_closing_whole_table_records_change_for_customer(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // Whole table bill: items 150 + cover 20 + 10% = 187.00; customer pays 200.00 cash => 13.00 change
        $this->post(route('payment.store', $primary->id), [
            'scope' => 'table',
            'party_size' => 2,
            'methods' => [
                ['type' => 'cash', 'amount' => 200.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $primary->id,
            'grand_total' => 187.00,
            'change_amount' => 13.00,
        ]);
        $this->assertDatabaseMissing('table_credit_entries', [
            'attendance_id' => $primary->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
        ]);
    }

    public function test_selected_tabs_checkout_creates_one_payment_per_tab_allocates_split_methods_and_keeps_remaining_open(): void
    {
        $venue = Venue::factory()->create();
        $user = $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        $tabC = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '4']);
        $third = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'service_location_id' => $primary->service_location_id,
            'tab_id' => $tabC->id,
            'party_size' => 1,
        ]);
        $product = Product::factory()->create(['price' => 30.00]);
        $order = Order::factory()->create(['attendance_id' => $third->id]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 30.00,
        ]);

        // Pay primary (100 + 10 cover + 10% = 121.00) and companion (50 + 10 cover + 10% = 66.00) together = 187.00
        // Split across Pix (100.00) + Credit Card (87.00); leave third tab open
        $this->post(route('payment.store', $primary->id), [
            'attendance_ids' => [$primary->id, $companion->id],
            'tab_party_sizes' => [
                $primary->id => 1,
                $companion->id => 1,
            ],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 100.00],
                ['type' => 'credit_card', 'amount' => 87.00],
            ],
        ])->assertRedirect(route('payment.show', $third->id));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('attendances', ['id' => $third->id, 'status' => 'open']);

        $primaryPayment = $primary->fresh()->payment()->with('paymentItems')->first();
        $companionPayment = $companion->fresh()->payment()->with('paymentItems')->first();

        $this->assertNotNull($primaryPayment);
        $this->assertNotNull($companionPayment);
        $this->assertSame(121.0, (float) $primaryPayment->grand_total);
        $this->assertSame(66.0, (float) $companionPayment->grand_total);
        $this->assertSame(121.0, $primaryPayment->paidAmount());
        $this->assertSame(66.0, $companionPayment->paidAmount());

        // Exact split totals preserved across both tabs
        $allItems = $primaryPayment->paymentItems->concat($companionPayment->paymentItems);
        $this->assertSame(100.0, round((float) $allItems->where('method', PaymentMethod::Pix)->sum('amount'), 2));
        $this->assertSame(87.0, round((float) $allItems->where('method', PaymentMethod::CreditCard)->sum('amount'), 2));

        // Payment show for remaining tab includes payer name & paid time for settled tabs
        $this->get(route('payment.show', $third->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Payment/Index')
                ->where("registeredPayments.{$primary->id}.created_by_name", $user->name)
                ->whereNot("registeredPayments.{$primary->id}.paid_at_time", null)
            );

        // Pay the last tab (30 + 10 cover + 10% = 44.00) -> table closes and redirects to attendances index
        $this->post(route('payment.store', $third->id), [
            'attendance_ids' => [$third->id],
            'tab_party_sizes' => [$third->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'debit_card', 'amount' => 44.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('attendances', ['id' => $third->id, 'status' => 'closed']);
    }

    public function test_selected_tabs_checkout_issues_credit_when_tabs_remain_and_records_change_on_final_close(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // Companion due: 50 + 10 cover + 10% = 66.00; Pix 70.00 while primary is open issues 4.00 table credit
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 70.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $companion->id,
            'grand_total' => 66.00,
            'change_amount' => 0.00,
        ]);
        $this->assertDatabaseHas('table_credit_entries', [
            'attendance_id' => $companion->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
            'amount' => 4.00,
        ]);

        // Primary due: 100 + 10 cover + 10% = 121.00; use 4.00 table credit + 146.00 Cash => 29.00 change and close table
        $this->post(route('payment.store', $primary->id), [
            'attendance_ids' => [$primary->id],
            'tab_party_sizes' => [$primary->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'table_credit', 'amount' => 4.00],
                ['type' => 'cash', 'amount' => 146.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $primary->id,
            'grand_total' => 121.00,
            'change_amount' => 29.00,
        ]);
    }

    public function test_selected_tabs_checkout_allows_partial_payment_and_later_tab_can_use_that_credit(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // Partial payment of 20.00 on primary (due 121.00) keeps primary open
        $this->post(route('payment.store', $primary->id), [
            'attendance_ids' => [$primary->id],
            'tab_party_sizes' => [$primary->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'credit_card', 'amount' => 20.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);
        $this->assertSame(20.0, $primary->fresh()->payment->paidAmount());

        // Companion (due 66.00) uses the 20.00 shared partial credit from primary + 46.00 Pix
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'table_credit', 'amount' => 20.00],
                ['type' => 'pix', 'amount' => 46.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertSame(66.0, $companion->fresh()->payment->paidAmount());
        $this->assertNull($primary->fresh()->payment);
    }

    public function test_only_first_payer_can_leave_credit_exceeding_remaining_table_and_second_payer_cannot_add_more_credit(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // First payer closes companion (66.00) with 226.00 => 160.00 credit (> primary remaining 121.00): ALLOWED for first payer
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 226.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('table_credit_entries', [
            'attendance_id' => $companion->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
            'amount' => 160.00,
        ]);

        // Second payer tries to add new payment while credit (160.00) already exceeds remaining table (121.00): REJECTED
        $this->post(route('payment.store', $primary->id), [
            'attendance_ids' => [$primary->id],
            'tab_party_sizes' => [$primary->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 10.00],
            ],
        ])->assertSessionHasErrors('methods');

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);

        // Second payer settles primary using available table credit (121.00) -> leftover 39.00 recorded as change and consumed
        $this->post(route('payment.store', $primary->id), [
            'attendance_ids' => [$primary->id],
            'tab_party_sizes' => [$primary->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'table_credit', 'amount' => 121.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $primary->id,
            'grand_total' => 121.00,
            'change_amount' => 39.00,
        ]);
        $this->assertSame(0.0, app(TableCreditService::class)->availableBalance($primary->fresh()));
    }

    public function test_second_payer_can_add_more_credit_up_to_remaining_table_but_not_above(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        $thirdTab = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '15']);
        $third = Attendance::factory()->create([
            'venue_id' => $venue->id,
            'service_location_id' => $primary->service_location_id,
            'tab_id' => $thirdTab->id,
            'party_size' => 1,
            'status' => AttendanceStatus::Open,
        ]);
        $thirdOrder = Order::factory()->create([
            'attendance_id' => $third->id,
        ]);
        OrderItem::factory()->create([
            'order_id' => $thirdOrder->id,
            'quantity' => 1,
            'unit_price' => 40.00,
        ]);

        // Companion due 66.00; third due (40+10)*1.1 = 55.00; primary due 121.00
        // First payer closes companion (66.00) with 86.00 => 20.00 credit (below remaining 176.00)
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 86.00],
            ],
        ])->assertRedirect();

        // Second payer tries to close third (55.00) with 200.00 (+145.00 credit -> total 165.00 > primary 121.00): REJECTED
        $this->post(route('payment.store', $third->id), [
            'attendance_ids' => [$third->id],
            'tab_party_sizes' => [$third->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 200.00],
            ],
        ])->assertSessionHasErrors('methods');

        $this->assertDatabaseHas('attendances', ['id' => $third->id, 'status' => 'open']);

        // Second payer closes third (55.00) with 75.00 (+20.00 credit -> total 40.00 <= primary 121.00): ALLOWED
        $this->post(route('payment.store', $third->id), [
            'attendance_ids' => [$third->id],
            'tab_party_sizes' => [$third->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 75.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('attendances', ['id' => $third->id, 'status' => 'closed']);
        $this->assertSame(40.0, app(TableCreditService::class)->availableBalance($primary->fresh()));
    }

    public function test_selected_tabs_checkout_allows_custom_cover_charge_amount_for_discounts(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // Companion items 50.00 + custom discounted cover 2.00 (instead of 10.00) + 10% (5.20) = 57.20
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'tab_cover_amounts' => [$companion->id => 2.00],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 57.20],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $companion->id,
            'items_total' => 50.00,
            'cover_charge_total' => 2.00,
            'service_fee_total' => 5.20,
            'grand_total' => 57.20,
        ]);
    }

    public function test_checkout_discount_enforces_establishment_settings_reason_and_limits(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);
        // Companion due: 50 + 10 cover + 10% = 66.00

        // 1. Disabled by default -> rejected
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'discount_amount' => 5.00,
            'discount_reason' => 'Cortesia',
            'methods' => [
                ['type' => 'pix', 'amount' => 61.00],
            ],
        ])->assertSessionHasErrors('discount_amount');

        // Enable discount with max amount 15.00 AND max percent 10% (effective cap on 66.00 = 6.60)
        VenueSettings::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->update([
                'checkout_discount_enabled' => true,
                'checkout_discount_max_amount' => 15.00,
                'checkout_discount_max_percent' => 10.00,
            ]);

        // 2. Missing reason -> rejected
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'discount_amount' => 5.00,
            'discount_reason' => '   ',
            'methods' => [
                ['type' => 'pix', 'amount' => 61.00],
            ],
        ])->assertSessionHasErrors('discount_reason');

        // 3. Above effective cap (10% of 66.00 = 6.60) -> rejected
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'discount_amount' => 10.00,
            'discount_reason' => 'Cliente fidelidade',
            'methods' => [
                ['type' => 'pix', 'amount' => 56.00],
            ],
        ])->assertSessionHasErrors('discount_amount');

        // 4. Within cap (6.00 <= 6.60) with reason -> succeeds and saves discount_amount + discount_reason
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'discount_amount' => 6.00,
            'discount_reason' => 'Cliente fidelidade',
            'methods' => [
                ['type' => 'pix', 'amount' => 60.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $companion->id,
            'discount_amount' => 6.00,
            'discount_reason' => 'Cliente fidelidade',
            'grand_total' => 60.00,
        ]);
    }

    public function test_selected_tabs_checkout_rejects_concurrently_paid_tab_with_operator_and_time(): void
    {
        $venue = Venue::factory()->create();
        $firstEmployee = $this->loginAs(UserRole::Owner, $venue);
        $firstEmployee->update(['name' => 'Luis']);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // First employee pays companion tab
        $this->post(route('payment.store', $companion->id), [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 66.00],
            ],
        ])->assertRedirect(route('payment.show', $primary->id));

        // Second request tries to pay both primary and already-paid companion
        $response = $this->post(route('payment.store', $primary->id), [
            'attendance_ids' => [$primary->id, $companion->id],
            'tab_party_sizes' => [
                $primary->id => 1,
                $companion->id => 1,
            ],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'methods' => [
                ['type' => 'pix', 'amount' => 187.00],
            ],
        ]);

        $response->assertSessionHasErrors(['attendance', 'concurrency_tab', 'concurrency_user', 'concurrency_time']);
        $errorMessage = session('errors')->first('attendance');
        $this->assertStringContainsString('Tab 3 was already paid by Luis at', $errorMessage);

        // Primary must remain open (transaction rolled back cleanly)
        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'open']);
    }

    public function test_closing_holder_tab_when_partial_payment_exceeds_its_bill_issues_surplus_as_table_credit_for_other_tabs(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [$primary, $companion] = $this->createTableAttendances($venue);

        // Partial table payment of 150.00 on primary
        $this->post(route('payment.store', $primary->id), [
            'scope' => 'table',
            'party_size' => 2,
            'methods' => [
                ['type' => 'pix', 'amount' => 150.00],
            ],
        ])->assertRedirect();

        // Close primary tab first (items 100 + cover 10 + 10% = 121.00; 150.00 paid => 29.00 surplus becomes table credit)
        $this->post(route('payment.store', $primary->id), [
            'scope' => 'tab',
            'return_attendance_id' => $companion->id,
            'party_size' => 1,
            'methods' => [],
        ])->assertRedirect(route('payment.show', ['attendance' => $companion->id, 'mode' => 'tab']));

        $this->assertDatabaseHas('attendances', ['id' => $primary->id, 'status' => 'closed']);
        $this->assertDatabaseHas('table_credit_entries', [
            'service_location_id' => $primary->service_location_id,
            'attendance_id' => $primary->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
            'amount' => 29.00,
        ]);

        // Companion uses the 29.00 credit + 37.00 cash to settle its 66.00 bill
        $this->post(route('payment.store', $companion->id), [
            'scope' => 'tab',
            'party_size' => 1,
            'methods' => [
                ['type' => 'table_credit', 'amount' => 29.00],
                ['type' => 'cash', 'amount' => 37.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
    }

    /**
     * @return array{0: Attendance, 1: Attendance}
     */
    public function test_single_attendance_payment_rejects_discounts(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        $attendance = $this->createAttendanceWithItems($venue, 50.00, 1);

        $this->post(route('payment.store', $attendance->id), [
            'discount_amount' => 5.00,
            'discount_reason' => 'Cortesia',
            'methods' => [['type' => 'pix', 'amount' => 50.00]],
        ])->assertSessionHasErrors('discount_amount');

        $this->assertDatabaseMissing('payments', ['attendance_id' => $attendance->id]);
    }

    public function test_discount_is_locked_once_a_partial_payment_exists(): void
    {
        $venue = Venue::factory()->create();
        $this->loginAs(UserRole::Owner, $venue);

        [, $companion] = $this->createTableAttendances($venue);
        VenueSettings::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->update(['checkout_discount_enabled' => true]);

        $payload = fn (float $discount, float $amount): array => [
            'attendance_ids' => [$companion->id],
            'tab_party_sizes' => [$companion->id => 1],
            'apply_cover' => true,
            'apply_service_fee' => true,
            'discount_amount' => $discount,
            'discount_reason' => 'Cortesia',
            'methods' => [['type' => 'pix', 'amount' => $amount]],
        ];

        // 66.00 - 6.00 = 60.00 due; pay 20.00 first (partial)
        $this->post(route('payment.store', $companion->id), $payload(6.00, 20.00))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'open']);

        // Removing or reducing the discount is refused
        $this->post(route('payment.store', $companion->id), $payload(0.00, 40.00))->assertSessionHasErrors('discount_amount');
        $this->post(route('payment.store', $companion->id), $payload(3.00, 40.00))->assertSessionHasErrors('discount_amount');

        // Raising it is refused too, since the only tab already has a payment
        $this->post(route('payment.store', $companion->id), $payload(10.00, 40.00))->assertSessionHasErrors('discount_amount');

        // Re-sending the locked discount settles the tab
        $this->post(route('payment.store', $companion->id), $payload(6.00, 40.00))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendances', ['id' => $companion->id, 'status' => 'closed']);
        $this->assertDatabaseHas('payments', [
            'attendance_id' => $companion->id,
            'discount_amount' => 6.00,
            'grand_total' => 60.00,
        ]);
    }

    private function createTableAttendances(Venue $venue): array
    {
        $location = ServiceLocation::factory()->create(['venue_id' => $venue->id, 'name' => 'Mesa 30']);
        $tabA = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '2']);
        $tabB = Tab::factory()->create(['venue_id' => $venue->id, 'code' => '3']);

        $primary = $this->createAttendanceWithItems($venue, 100.00, 2);
        $primary->update([
            'service_location_id' => $location->id,
            'tab_id' => $tabA->id,
        ]);

        $companion = Attendance::factory()->open()->create([
            'venue_id' => $venue->id,
            'service_location_id' => $location->id,
            'tab_id' => $tabB->id,
            'party_size' => 1,
        ]);
        $product = Product::factory()->create(['price' => 50.00]);
        $order = Order::factory()->create(['attendance_id' => $companion->id]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 50.00,
        ]);

        return [$primary, $companion];
    }
}
