<?php

namespace App\Http\Controllers\Payment;

use App\Actions\Payment\RegisterPaymentAction;
use App\Enums\AttendanceStatus;
use App\Enums\PaymentMethod;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Models\Fiscal\FiscalNote;
use App\Models\Orders\Attendance;
use App\Models\Payment\Payment;
use App\Models\Settings\CoverChargeOption;
use App\Models\Settings\VenueSettings;
use App\Models\User;
use App\Services\Payment\PaymentService;
use App\Services\Payment\TableCreditService;
use App\Support\NotaFlows\NotaFlowsMensagensEmissao;
use App\Support\VenueOperationConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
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
            'attendanceChannel:id,name,requires_tab,uses_service_location',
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

        $payerIds = $tableAttendances
            ->pluck('payment.created_by')
            ->push($attendance->payment?->created_by)
            ->filter()
            ->unique()
            ->values();

        $payerNames = $payerIds->isEmpty()
            ? collect()
            : User::query()->whereIn('id', $payerIds)->pluck('name', 'id');

        $registeredPayments = $tableAttendances->mapWithKeys(
            fn (Attendance $tab): array => [(string) $tab->id => $this->paymentPayload($tab->payment, $payerNames)],
        );

        $opConfig = VenueOperationConfig::forVenue(
            venueId: $attendance->venue_id,
            openAttendances: $tableAttendances,
        );

        $usesTabsForPayment = $opConfig->tabsEnabled
            && (
                (bool) $attendance->attendanceChannel?->requires_tab
                || $tableAttendances->contains(fn (Attendance $tab): bool => $tab->hasTab())
            );

        $paymentLocationLabel = $attendance->attendanceChannel?->uses_service_location
            ? ($attendance->attendanceChannel->name ?: $opConfig->locationLabel)
            : $opConfig->locationLabel;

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
                ->where('amount', '>', 0)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'amount']),
            'serviceFeePercent' => (float) $settings->service_fee_percent,
            'checkoutDiscountEnabled' => (bool) $settings->checkout_discount_enabled,
            'checkoutDiscountMaxAmount' => $settings->checkout_discount_max_amount !== null ? (float) $settings->checkout_discount_max_amount : null,
            'checkoutDiscountMaxPercent' => $settings->checkout_discount_max_percent !== null ? (float) $settings->checkout_discount_max_percent : null,
            'tableCreditBalance' => $this->tableCreditService->availableBalance($attendance),
            'canIssueTableCredit' => $attendance->service_location_id !== null,
            'usesTabs' => $usesTabsForPayment,
            'locationLabel' => $paymentLocationLabel,
            'registeredPayment' => $this->paymentPayload($attendance->payment, $payerNames),
            'registeredPayments' => $registeredPayments,
            'fiscalNote' => $this->fiscalNotePayload((string) $attendance->id),
        ]);
    }

    /**
     * Selo somente leitura da NFC-e no pagamento (T5.8, D9; T7.5, D3).
     *
     * @return array{estado: string, mensagem: ?string, cancelamento_estado: ?string}|null
     */
    private function fiscalNotePayload(string $attendanceId): ?array
    {
        $nota = FiscalNote::query()
            ->where('attendance_id', $attendanceId)
            ->orderByDesc('tentativa')
            ->orderByDesc('created_at')
            ->first();

        if ($nota === null) {
            return null;
        }

        return [
            'estado' => $nota->estado->value,
            'mensagem' => $nota->motivo_codigo !== null
                ? NotaFlowsMensagensEmissao::paraCodigo($nota->motivo_codigo)
                : null,
            'cancelamento_estado' => $nota->cancelamento_estado?->value,
        ];
    }

    public function store(Attendance $attendance, StorePaymentRequest $request, RegisterPaymentAction $action): RedirectResponse
    {
        if ($request->filled('attendance_ids')) {
            $action->executeSelected($attendance, $request);

            $remaining = $attendance->fresh()->openTableAttendances();

            if ($remaining->isNotEmpty()) {
                return redirect()->route('payment.show', $remaining->first());
            }

            return redirect()->route('attendances.index');
        }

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

    /**
     * @param  Collection<string, string>  $payerNames
     * @return array<string, mixed>|null
     */
    private function paymentPayload(?Payment $payment, Collection $payerNames): ?array
    {
        if ($payment === null) {
            return null;
        }

        $payment->loadMissing('paymentItems');
        $paidTimestamp = $payment->paymentItems->max('created_at') ?? $payment->updated_at ?? $payment->created_at;

        return [
            'id' => $payment->id,
            'party_size' => $payment->party_size,
            'apply_cover' => (bool) $payment->apply_cover,
            'apply_service_fee' => (bool) $payment->apply_service_fee,
            'cover_quantities' => $payment->cover_quantities ?? [],
            'cover_charge_total' => (float) $payment->cover_charge_total,
            'service_fee_total' => (float) $payment->service_fee_total,
            'discount_amount' => (float) ($payment->discount_amount ?? 0),
            'discount_reason' => $payment->discount_reason,
            'grand_total' => (float) $payment->grand_total,
            'change_amount' => (float) ($payment->change_amount ?? 0),
            'paid_amount' => $payment->paidAmount(),
            'remaining_amount' => $payment->remainingAmount(),
            'created_by_name' => $payment->created_by ? ($payerNames->get((string) $payment->created_by) ?? null) : null,
            'paid_at' => $paidTimestamp?->toIso8601String(),
            'paid_at_time' => $paidTimestamp?->timezone(config('app.timezone'))->format('H:i'),
            'items' => $payment->paymentItems->map(fn ($item): array => [
                'id' => $item->id,
                'method' => $item->method?->value ?? $item->method,
                'amount' => (float) $item->amount,
                'notes' => $item->notes,
            ])->values()->all(),
        ];
    }
}
