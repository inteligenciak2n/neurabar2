<?php

namespace Tests\Feature\Payment;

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
        $this->assertEquals(100.00, $totals['cover_charge_total']);
        $this->assertEquals(20.00, $totals['service_fee_total']);
        $this->assertEquals(220.00, $totals['grand_total']);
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
                ['type' => 'cash', 'amount' => 198.00],
            ],
        ])->assertRedirect(route('attendances.index'));

        $this->assertDatabaseHas('payments', [
            'attendance_id' => $attendance->id,
            'cover_charge_total' => 80.00,
            'grand_total' => 198.00,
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

    /**
     * @return array{0: Attendance, 1: Attendance}
     */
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
