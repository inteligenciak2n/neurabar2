<?php

namespace App\Http\Controllers\Payment;

use App\Actions\Payment\RegisterPaymentAction;
use App\Enums\AttendanceStatus;
use App\Enums\PaymentMethod;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Models\Orders\Attendance;
use App\Models\Payment\Payment;
use App\Models\Settings\CoverChargeOption;
use App\Models\Settings\VenueSettings;
use App\Services\Payment\PaymentService;
use App\Services\Payment\TableCreditService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class PaymentController
{
    public function __construct(
        private PaymentService $paymentService,
        private TableCreditService $tableCreditService,
    ) {}

    public function show(Attendance $attendance): Response
    {
        $attendance->load([
            'orders.items.modifiers.modifierOption',
            'orders.items.product',
            'orders.items.combo',
            'orders.items.preparationStatus:id,name,color,is_final',
            'serviceLocation',
            'tab',
            'payment.paymentItems',
            'attendanceChannel:id,name',
        ]);

        $tableAttendances = $attendance->tableAttendancesForBilling();
        $tableAttendances->load([
            'tab:id,code',
            'serviceLocation:id,name',
            'attendanceChannel:id,name',
            'payment.paymentItems',
            'orders' => fn ($q) => $q->latest(),
            'orders.items.product:id,name',
            'orders.items.combo:id,name',
            'orders.items.modifiers',
            'orders.items.preparationStatus:id,name,color,is_final',
        ]);

        $tableAttendances->each(function (Attendance $tab): void {
            $tab->setAttribute('is_settled', $tab->payment?->isSettled() ?? false);
            $tab->setAttribute('paid_amount', $tab->payment?->paidAmount() ?? 0.0);
            $tab->setAttribute('items_total', $this->paymentService->itemsTotal($tab));
        });

        $openUnsettled = $tableAttendances
            ->filter(fn (Attendance $tab): bool => $tab->status === AttendanceStatus::Open && ! ($tab->payment?->isSettled() ?? false))
            ->values();

        $totals = $this->paymentService->calculateTotal(
            $attendance,
            $attendance->party_size,
            0.0,
            [],
            true,
            true,
            $openUnsettled->isEmpty() ? collect([$attendance]) : $openUnsettled,
        );
        $perPerson = isset($totals['grand_total']) && $attendance->party_size > 0
            ? $this->paymentService->splitTotal((float) $totals['grand_total'], (int) $attendance->party_size)
            : null;

        $settings = VenueSettings::withoutGlobalScopes()
            ->where('venue_id', $attendance->venue_id)
            ->firstOrFail();

        $pending = $this->paymentService->pendingItemsSummary(
            $tableAttendances->filter(fn (Attendance $tab): bool => $tab->status === AttendanceStatus::Open),
        );

        $registeredPayments = $tableAttendances->mapWithKeys(
            fn (Attendance $tab): array => [(string) $tab->id => $this->paymentPayload($tab->payment)],
        );

        return Inertia::render('Payment/Index', [
            'attendance' => $attendance,
            'tableAttendances' => $tableAttendances->values(),
            'totals' => $totals,
            'perPerson' => $perPerson,
            'pendingItemsCount' => $pending['count'],
            'pendingItemsQuantity' => $pending['quantity'],
            'paymentMethods' => PaymentMethod::values(),
            'coverChargePerPerson' => (float) $settings->cover_charge,
            'coverChargeOptions' => CoverChargeOption::query()
                ->where('venue_id', $attendance->venue_id)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'amount']),
            'serviceFeePercent' => (float) $settings->service_fee_percent,
            'tableCreditBalance' => $this->tableCreditService->availableBalance($attendance),
            'canIssueTableCredit' => $attendance->service_location_id !== null,
            'registeredPayment' => $this->paymentPayload($attendance->payment),
            'registeredPayments' => $registeredPayments,
        ]);
    }

    public function store(Attendance $attendance, StorePaymentRequest $request, RegisterPaymentAction $action): RedirectResponse
    {
        $action->execute($attendance, $request);

        $returnAttendanceId = $request->validated('return_attendance_id') ?? null;
        $scope = $request->validated('scope') ?? 'table';
        $attendance = $attendance->fresh();
        $remaining = $attendance->openTableAttendances();

        if ($attendance->status === AttendanceStatus::Closed) {
            $parameters = $scope === 'tab' ? ['mode' => 'tab'] : [];

            if ($returnAttendanceId && $remaining->contains(fn (Attendance $open): bool => $open->id === $returnAttendanceId)) {
                return redirect()->route('payment.show', ['attendance' => $returnAttendanceId, ...$parameters]);
            }

            $next = $remaining->first();

            if ($next) {
                return redirect()->route('payment.show', ['attendance' => $next, ...$parameters]);
            }

            return redirect()->route('attendances.index');
        }

        return redirect()->route('payment.show', $attendance);
    }

    /** @return array<string, mixed>|null */
    private function paymentPayload(?Payment $payment): ?array
    {
        if ($payment === null) {
            return null;
        }

        $payment->loadMissing('paymentItems');

        return [
            'id' => $payment->id,
            'party_size' => $payment->party_size,
            'apply_cover' => (bool) $payment->apply_cover,
            'apply_service_fee' => (bool) $payment->apply_service_fee,
            'cover_quantities' => $payment->cover_quantities ?? [],
            'paid_amount' => $payment->paidAmount(),
            'remaining_amount' => $payment->remainingAmount(),
            'items' => $payment->paymentItems->map(fn ($item): array => [
                'id' => $item->id,
                'method' => $item->method?->value ?? $item->method,
                'amount' => (float) $item->amount,
                'notes' => $item->notes,
            ])->values()->all(),
        ];
    }
}
