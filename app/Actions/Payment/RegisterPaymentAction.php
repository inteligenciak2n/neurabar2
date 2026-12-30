<?php

namespace App\Actions\Payment;

use App\Actions\Orders\CloseAttendanceAction;
use App\Enums\AttendanceStatus;
use App\Enums\PaymentMethod;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Models\Orders\Attendance;
use App\Models\Payment\Payment;
use App\Models\Settings\VenueSettings;
use App\Models\User;
use App\Services\Payment\PaymentService;
use App\Services\Payment\TableCreditService;
use App\Support\OperationalConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegisterPaymentAction
{
    public function __construct(
        private PaymentService $paymentService,
        private CloseAttendanceAction $closeAttendanceAction,
        private TableCreditService $tableCreditService,
    ) {}

    public function execute(Attendance $attendance, StorePaymentRequest $request): Payment
    {
        return DB::connection(OperationalConnection::current())->transaction(function () use ($attendance, $request): Payment {
            $lockQuery = Attendance::query()->orderBy('id')->lockForUpdate();

            if ($attendance->service_location_id !== null) {
                $lockQuery->where('venue_id', $attendance->venue_id)
                    ->where('service_location_id', $attendance->service_location_id)
                    ->open();
            } else {
                $lockQuery->whereKey($attendance->id);
            }

            $lockQuery->get(['id']);

            $locked = Attendance::query()->whereKey($attendance->id)->firstOrFail();

            return $this->registerPayment($locked, $request);
        });
    }

    private function registerPayment(Attendance $attendance, StorePaymentRequest $request): Payment
    {
        if ($attendance->status !== AttendanceStatus::Open) {
            throw ValidationException::withMessages([
                'attendance' => 'Cannot register payment for a closed attendance.',
            ]);
        }

        $existing = $attendance->payment()->with('paymentItems')->first();

        if ($existing?->isSettled()) {
            throw ValidationException::withMessages([
                'attendance' => 'This attendance already has a full payment.',
            ]);
        }

        $this->closeAttendanceAction->assertTableHasNoUnlinkedItems($attendance);

        $validated = $request->validated();

        if (round((float) ($validated['discount_amount'] ?? 0), 2) > 0) {
            throw ValidationException::withMessages([
                'discount_amount' => 'Discounts can only be applied when paying selected tabs.',
            ]);
        }

        $applyCover = $request->has('apply_cover') ? $request->boolean('apply_cover') : true;
        $applyServiceFee = $request->has('apply_service_fee') ? $request->boolean('apply_service_fee') : true;
        $partySize = isset($validated['party_size']) ? (int) $validated['party_size'] : (int) $attendance->party_size;
        $coverQuantities = $applyCover ? ($validated['cover_quantities'] ?? []) : [];
        $scope = $validated['scope'] ?? 'table';
        $billAttendances = $this->billAttendances($attendance, $scope);
        $extraPartialPayments = collect();

        if ($scope !== 'tab') {
            $openPartials = $billAttendances
                ->map(fn (Attendance $open): ?Payment => $open->payment)
                ->filter(fn (?Payment $payment): bool => $payment !== null && ! $payment->isSettled() && $payment->paidAmount() > 0.009)
                ->values();

            if ($existing === null && $openPartials->isNotEmpty()) {
                $existing = $openPartials->first();
            }

            if ($existing !== null) {
                $extraPartialPayments = $openPartials
                    ->reject(fn (Payment $payment): bool => $payment->id === $existing->id)
                    ->values();
            }
        }

        $totals = $this->paymentService->calculateTotal(
            $attendance,
            $partySize,
            0.0,
            $coverQuantities,
            $applyCover,
            $applyServiceFee,
            $billAttendances,
        );
        $methods = collect($validated['methods'] ?? []);
        $tendered = round($methods
            ->reject(fn ($method): bool => ($method['type'] ?? '') === PaymentMethod::TableCredit->value)
            ->sum(fn ($method): float => (float) $method['amount']), 2);
        $creditUsed = round($methods
            ->filter(fn ($method): bool => ($method['type'] ?? '') === PaymentMethod::TableCredit->value)
            ->sum(fn ($method): float => (float) $method['amount']), 2);
        $methodsTotal = round($tendered + $creditUsed, 2);
        $alreadyPaid = round(
            ($existing?->paidAmount() ?? 0.0)
            + (float) $extraPartialPayments->sum(fn (Payment $payment): float => $payment->paidAmount()),
            2,
        );
        $remaining = round($totals['grand_total'] - $alreadyPaid, 2);
        $isAlreadyCovered = $alreadyPaid > 0.009 && $remaining <= 0.01;
        $ledgerCredit = $this->tableCreditService->availableBalance($attendance);
        $sharedPartialCredit = $scope === 'tab'
            ? $this->tableCreditService->sharedPartialBalance($attendance, $attendance->id)
            : 0.0;
        $availableCredit = round($ledgerCredit + $sharedPartialCredit, 2);
        $canHoldCredit = $attendance->service_location_id !== null;

        if ($creditUsed > 0.01) {
            if (! $canHoldCredit) {
                throw ValidationException::withMessages([
                    'methods' => 'Table credit can only be used at a table.',
                ]);
            }

            if ($creditUsed - $availableCredit > 0.01) {
                throw ValidationException::withMessages([
                    'methods' => 'There is not enough table credit for this payment.',
                ]);
            }

            if ($creditUsed - max($remaining, 0) > 0.01) {
                throw ValidationException::withMessages([
                    'methods' => 'Table credit cannot exceed the remaining amount.',
                ]);
            }
        }

        $remainingAfterCredit = round(max($remaining - $creditUsed, 0), 2);
        $overpay = round($tendered - $remainingAfterCredit, 2);

        if ($overpay > 0.01 && ! $canHoldCredit) {
            throw ValidationException::withMessages([
                'methods' => 'The sum of payment methods cannot exceed the remaining amount.',
            ]);
        }

        if ($overpay < 0.01) {
            $overpay = 0.0;
        }

        if ($methodsTotal <= 0.009 && ! $isAlreadyCovered) {
            throw ValidationException::withMessages([
                'methods' => 'The sum of payment methods must be greater than zero.',
            ]);
        }

        $priorSurplus = $isAlreadyCovered
            ? round(max($alreadyPaid - $totals['grand_total'], 0), 2)
            : 0.0;
        $hasOtherOpenTabs = $scope === 'tab'
            && $attendance->service_location_id !== null
            && $attendance->openTableAttendances()
                ->contains(fn (Attendance $open): bool => $open->id !== $attendance->id);
        $totalSurplus = round($overpay + $priorSurplus, 2);
        $creditToIssue = ($canHoldCredit && $hasOtherOpenTabs && $totalSurplus > 0.01) ? $totalSurplus : 0.0;
        $changeAmount = (! ($canHoldCredit && $hasOtherOpenTabs) && $totalSurplus > 0.01) ? $totalSurplus : 0.0;

        $payment = DB::connection(OperationalConnection::current())->transaction(function () use (
            $attendance,
            $existing,
            $extraPartialPayments,
            $totals,
            $validated,
            $partySize,
            $coverQuantities,
            $applyCover,
            $applyServiceFee,
            $request,
            $methodsTotal,
            $alreadyPaid,
            $billAttendances,
            $scope,
            $creditUsed,
            $overpay,
            $creditToIssue,
            $changeAmount,
        ): Payment {
            $paymentAttributes = [
                'items_total' => $totals['items_total'],
                'cover_charge_total' => $totals['cover_charge_total'],
                'service_fee_total' => $totals['service_fee_total'],
                'delivery_fee_total' => $totals['delivery_fee_total'],
                'grand_total' => $totals['grand_total'],
                'change_amount' => $changeAmount,
                'party_size' => $partySize,
                'apply_cover' => $applyCover,
                'apply_service_fee' => $applyServiceFee,
                'cover_quantities' => $coverQuantities,
            ];

            if ($existing) {
                $existing->update($paymentAttributes);
                $payment = $existing;
            } else {
                $payment = Payment::create([
                    ...$paymentAttributes,
                    'attendance_id' => $attendance->id,
                    'created_by' => $request->user()->id,
                ]);
            }

            foreach ($extraPartialPayments as $extraPayment) {
                $extraPayment->paymentItems()->update(['payment_id' => $payment->id]);
                $extraPayment->delete();
            }

            foreach ($validated['methods'] ?? [] as $methodData) {
                if (($methodData['type'] ?? '') === PaymentMethod::TableCredit->value) {
                    continue;
                }

                $payment->paymentItems()->create([
                    'method' => $methodData['type'],
                    'amount' => $methodData['amount'],
                    'notes' => $methodData['notes'] ?? null,
                ]);
            }

            $attendance->update(['party_size' => $partySize]);
            $this->aplicarDocumentoConsumidor($billAttendances, $validated['customer_document'] ?? null);

            if ($creditUsed > 0.01) {
                $lockedLedgerCredit = $this->tableCreditService->availableBalance($attendance, true);
                $fromLedger = round(min($creditUsed, $lockedLedgerCredit), 2);
                $fromPartial = round($creditUsed - $fromLedger, 2);

                if ($fromLedger > 0.01) {
                    $payment->paymentItems()->create([
                        'method' => PaymentMethod::TableCredit->value,
                        'amount' => $fromLedger,
                        'notes' => null,
                    ]);
                    $this->tableCreditService->consume($attendance, $payment, $fromLedger, $request->user()->id);
                }

                if ($fromPartial > 0.01) {
                    $transferred = $this->tableCreditService->transferFromOpenPartials(
                        $attendance,
                        $payment,
                        $fromPartial,
                        $attendance->id,
                    );

                    if ($fromPartial - $transferred > 0.01) {
                        throw ValidationException::withMessages([
                            'methods' => 'There is not enough table credit for this payment.',
                        ]);
                    }
                }
            }

            if ($creditToIssue > 0.01) {
                $this->tableCreditService->issue($attendance, $payment, $creditToIssue, $request->user()->id);
            }

            $applied = round($methodsTotal - $overpay, 2);
            $paidTotal = round($alreadyPaid + $applied, 2);

            if ($totals['grand_total'] - $paidTotal <= 0.01) {
                $this->closeAttendanceAction->execute($attendance->fresh());

                if ($scope !== 'tab') {
                    foreach ($billAttendances as $companion) {
                        if ($companion->id === $attendance->id) {
                            continue;
                        }

                        $companion = $companion->fresh();

                        if ($companion !== null && $companion->status === AttendanceStatus::Open) {
                            $this->closeAttendanceAction->execute($companion, false);
                        }
                    }
                }
            }

            return $payment->fresh('paymentItems');
        });

        return $payment;
    }

    /**
     * Pay one or more selected tabs of a table in a single atomic transaction,
     * creating/updating one payment record per selected tab and allocating
     * split payment methods proportionally across tabs.
     *
     * @return Collection<int, Payment>
     */
    public function executeSelected(Attendance $contextAttendance, StorePaymentRequest $request): Collection
    {
        $validated = $request->validated();
        $selectedIds = collect($validated['attendance_ids'] ?? [])
            ->map(fn ($id): string => (string) $id)
            ->unique()
            ->values();

        if ($selectedIds->isEmpty()) {
            throw ValidationException::withMessages([
                'attendance_ids' => 'Select at least one tab to pay.',
            ]);
        }

        $this->closeAttendanceAction->assertTableHasNoUnlinkedItems($contextAttendance);

        $applyCover = $request->has('apply_cover') ? $request->boolean('apply_cover') : true;
        $applyServiceFee = $request->has('apply_service_fee') ? $request->boolean('apply_service_fee') : true;
        $tabPartySizes = $validated['tab_party_sizes'] ?? [];
        $tabCoverQuantities = $validated['tab_cover_quantities'] ?? [];
        $tabCoverAmounts = $validated['tab_cover_amounts'] ?? [];
        $sharedCoverQuantities = $applyCover ? ($validated['cover_quantities'] ?? []) : [];

        return DB::connection(OperationalConnection::current())->transaction(function () use (
            $contextAttendance,
            $selectedIds,
            $validated,
            $applyCover,
            $applyServiceFee,
            $tabPartySizes,
            $tabCoverQuantities,
            $tabCoverAmounts,
            $sharedCoverQuantities,
            $request,
        ): Collection {
            $query = Attendance::query()
                ->where('venue_id', $contextAttendance->venue_id)
                ->whereIn('id', $selectedIds)
                ->lockForUpdate();

            if ($contextAttendance->service_location_id !== null) {
                $query->where('service_location_id', $contextAttendance->service_location_id);
            } else {
                $query->whereKey($contextAttendance->id);
            }

            $targets = $query
                ->with(['tab:id,code', 'payment.paymentItems', 'orders.items.modifiers'])
                ->get()
                ->sortBy(fn (Attendance $item): int => (int) $selectedIds->search((string) $item->id))
                ->values();

            if ($targets->count() !== $selectedIds->count()) {
                throw ValidationException::withMessages([
                    'attendance' => 'One or more selected tabs do not belong to this table.',
                ]);
            }

            foreach ($targets as $target) {
                if ($target->status !== AttendanceStatus::Open || ($target->payment?->isSettled() ?? false)) {
                    $tabLabel = (string) ($target->tab?->code ?? $target->code ?? $target->customer_identifier ?? '');
                    $payerName = $target->payment?->created_by
                        ? (User::query()->whereKey($target->payment->created_by)->value('name') ?? 'another staff member')
                        : 'another staff member';
                    $paidTimestamp = $target->payment?->paymentItems->max('created_at')
                        ?? $target->closed_at
                        ?? $target->payment?->updated_at
                        ?? now();
                    $paidTime = $paidTimestamp->timezone(config('app.timezone'))->format('H:i');

                    throw ValidationException::withMessages([
                        'attendance' => "Tab {$tabLabel} was already paid by {$payerName} at {$paidTime}",
                        'concurrency_tab' => $tabLabel,
                        'concurrency_user' => $payerName,
                        'concurrency_time' => $paidTime,
                    ]);
                }
            }

            $this->aplicarDocumentoConsumidor($targets, $validated['customer_document'] ?? null);

            $otherOpenAttendances = $contextAttendance->service_location_id !== null
                ? Attendance::query()
                    ->open()
                    ->where('venue_id', $contextAttendance->venue_id)
                    ->where('service_location_id', $contextAttendance->service_location_id)
                    ->whereNotIn('id', $selectedIds)
                    ->with(['payment.paymentItems', 'orders.items.modifiers'])
                    ->lockForUpdate()
                    ->get()
                : collect();

            $otherOpenRemainingCents = 0;
            $otherOpenPartialCents = 0;

            foreach ($otherOpenAttendances as $other) {
                $otherPayment = $other->payment;
                $otherTotals = $this->paymentService->calculateTotal(
                    $other,
                    $otherPayment?->party_size ?? $other->party_size,
                    0.0,
                    $otherPayment?->cover_quantities ?? [],
                    $otherPayment?->apply_cover ?? true,
                    $otherPayment?->apply_service_fee ?? true,
                    [$other],
                    ($otherPayment !== null && $otherPayment->apply_cover) ? (float) $otherPayment->cover_charge_total : null,
                    (float) ($otherPayment?->discount_amount ?? 0),
                );
                $otherAlreadyPaid = $otherPayment?->paidAmount() ?? 0.0;
                $otherRemaining = round(max($otherTotals['grand_total'] - $otherAlreadyPaid, 0), 2);
                $otherOpenRemainingCents += (int) round($otherRemaining * 100);

                if ($otherPayment !== null && ! $otherPayment->isSettled() && $otherAlreadyPaid > 0.009) {
                    $otherOpenPartialCents += (int) round($otherAlreadyPaid * 100);
                }
            }

            $canHoldCredit = $contextAttendance->service_location_id !== null;
            $hasOtherOpenTabs = $canHoldCredit && $otherOpenAttendances->isNotEmpty();

            $settings = VenueSettings::withoutGlobalScopes()
                ->where('venue_id', $contextAttendance->venue_id)
                ->firstOrFail();

            $tabSpecs = [];
            $grossSelectedCents = 0;

            foreach ($targets as $index => $target) {
                $tabId = (string) $target->id;
                $partySize = array_key_exists($tabId, $tabPartySizes)
                    ? max((int) $tabPartySizes[$tabId], 0)
                    : max((int) ($target->party_size ?? 1), 0);

                $coverQuantities = [];
                if ($applyCover) {
                    if (array_key_exists($tabId, $tabCoverQuantities)) {
                        $coverQuantities = $tabCoverQuantities[$tabId];
                    } elseif ($index === 0 && ! empty($sharedCoverQuantities)) {
                        $coverQuantities = $sharedCoverQuantities;
                    }
                }

                $coverOverride = ($applyCover && array_key_exists($tabId, $tabCoverAmounts) && $tabCoverAmounts[$tabId] !== null)
                    ? round(max((float) $tabCoverAmounts[$tabId], 0), 2)
                    : null;

                $totals = $this->paymentService->calculateTotal(
                    $target,
                    $partySize,
                    0.0,
                    $coverQuantities,
                    $applyCover,
                    $applyServiceFee,
                    [$target],
                    $coverOverride,
                );

                $grossCents = (int) round($totals['grand_total'] * 100);
                $grossSelectedCents += $grossCents;

                $tabSpecs[] = [
                    'attendance' => $target,
                    'existing' => $target->payment,
                    'party_size' => $partySize,
                    'cover_quantities' => $coverQuantities,
                    'totals' => $totals,
                    'gross_cents' => $grossCents,
                    'discount_cents' => 0,
                    'discount_reason' => null,
                ];
            }

            $requestedDiscount = round(max((float) ($validated['discount_amount'] ?? 0), 0), 2);
            $discountReason = trim((string) ($validated['discount_reason'] ?? ''));
            $requestedDiscountCents = (int) round($requestedDiscount * 100);

            $lockedDiscountCents = 0;

            foreach ($tabSpecs as $idx => $spec) {
                $existingPayment = $spec['existing'];
                $isLocked = $existingPayment !== null && $existingPayment->paidAmount() > 0.009;
                $tabSpecs[$idx]['discount_locked'] = $isLocked;

                if ($isLocked) {
                    $lockedCents = min($spec['gross_cents'], (int) round(((float) $existingPayment->discount_amount) * 100));
                    $tabSpecs[$idx]['discount_cents'] = $lockedCents;
                    $tabSpecs[$idx]['discount_reason'] = $lockedCents > 0 ? $existingPayment->discount_reason : null;
                    $lockedDiscountCents += $lockedCents;
                }
            }

            if ($requestedDiscountCents - $lockedDiscountCents < -1) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'The discount cannot be changed after a partial payment has been registered.',
                ]);
            }

            $newDiscountCents = $requestedDiscountCents - $lockedDiscountCents > 1
                ? $requestedDiscountCents - $lockedDiscountCents
                : 0;

            if ($newDiscountCents > 0) {
                if (! $settings->checkout_discount_enabled) {
                    throw ValidationException::withMessages([
                        'discount_amount' => 'Checkout discount is disabled in establishment settings.',
                    ]);
                }

                if ($discountReason === '') {
                    throw ValidationException::withMessages([
                        'discount_reason' => 'Please enter a reason for the discount.',
                    ]);
                }

                $maxAllowedCents = $grossSelectedCents;

                if ($settings->checkout_discount_max_amount !== null) {
                    $maxAllowedCents = min($maxAllowedCents, (int) round(((float) $settings->checkout_discount_max_amount) * 100));
                }

                if ($settings->checkout_discount_max_percent !== null) {
                    $percentCapCents = (int) round($grossSelectedCents * ((float) $settings->checkout_discount_max_percent / 100));
                    $maxAllowedCents = min($maxAllowedCents, $percentCapCents);
                }

                if ($requestedDiscountCents - $maxAllowedCents > 1) {
                    throw ValidationException::withMessages([
                        'discount_amount' => 'Discount exceeds the maximum limit allowed by establishment settings.',
                    ]);
                }

                $unlockedIdxs = array_keys(array_filter($tabSpecs, fn (array $spec): bool => ! $spec['discount_locked']));
                $unlockedGrossCents = (int) array_sum(array_map(fn (int $idx): int => $tabSpecs[$idx]['gross_cents'], $unlockedIdxs));

                if ($unlockedGrossCents <= 0) {
                    throw ValidationException::withMessages([
                        'discount_amount' => 'The discount cannot be changed after a partial payment has been registered.',
                    ]);
                }

                $discountToDistribute = min($newDiscountCents, $unlockedGrossCents);
                $allocatedSum = 0;
                $remainders = [];

                foreach ($unlockedIdxs as $idx) {
                    $exact = ($discountToDistribute * $tabSpecs[$idx]['gross_cents']) / $unlockedGrossCents;
                    $floored = min($tabSpecs[$idx]['gross_cents'], (int) floor($exact));
                    $tabSpecs[$idx]['discount_cents'] = $floored;
                    $remainders[$idx] = $exact - $floored;
                    $allocatedSum += $floored;
                }

                $leftover = $discountToDistribute - $allocatedSum;

                if ($leftover > 0) {
                    arsort($remainders);
                    foreach (array_keys($remainders) as $idx) {
                        if ($leftover <= 0) {
                            break;
                        }

                        if ($tabSpecs[$idx]['discount_cents'] < $tabSpecs[$idx]['gross_cents']) {
                            $tabSpecs[$idx]['discount_cents']++;
                            $leftover--;
                        }
                    }
                }

                foreach ($unlockedIdxs as $idx) {
                    if ($tabSpecs[$idx]['discount_cents'] > 0) {
                        $tabSpecs[$idx]['discount_reason'] = $discountReason;
                    }
                }
            }

            $totalRemainingCents = 0;
            $selectedAlreadyPaidCents = 0;
            $selectedPriorSurplusCents = 0;

            foreach ($tabSpecs as $idx => $spec) {
                $discountAmount = round($spec['discount_cents'] / 100, 2);
                $netGrandTotal = round(max(($spec['gross_cents'] - $spec['discount_cents']) / 100, 0), 2);
                $tabSpecs[$idx]['totals']['discount_amount'] = $discountAmount;
                $tabSpecs[$idx]['totals']['grand_total'] = $netGrandTotal;

                $existingPayment = $spec['existing'];
                $alreadyPaid = $existingPayment?->paidAmount() ?? 0.0;
                $remaining = round(max($netGrandTotal - $alreadyPaid, 0), 2);
                $priorSurplus = round(max($alreadyPaid - $netGrandTotal, 0), 2);
                $remainingCents = (int) round($remaining * 100);
                $totalRemainingCents += $remainingCents;
                $selectedAlreadyPaidCents += (int) round($alreadyPaid * 100);
                $selectedPriorSurplusCents += (int) round($priorSurplus * 100);

                $tabSpecs[$idx]['already_paid'] = $alreadyPaid;
                $tabSpecs[$idx]['remaining'] = $remaining;
                $tabSpecs[$idx]['remaining_cents'] = $remainingCents;
                $tabSpecs[$idx]['prior_surplus'] = $priorSurplus;
            }

            $methods = collect($validated['methods'] ?? [])
                ->map(fn (array $method): array => [
                    'type' => (string) $method['type'],
                    'amount' => round((float) $method['amount'], 2),
                    'amount_cents' => (int) round(((float) $method['amount']) * 100),
                    'notes' => $method['notes'] ?? null,
                ])
                ->filter(fn (array $method): bool => $method['amount_cents'] > 0)
                ->values();

            $creditUsedCents = (int) $methods
                ->filter(fn (array $method): bool => $method['type'] === PaymentMethod::TableCredit->value)
                ->sum('amount_cents');
            $methodsTotalCents = (int) $methods->sum('amount_cents');
            $newTenderCents = max($methodsTotalCents - $creditUsedCents, 0);

            $availableLedgerCreditCents = $canHoldCredit
                ? (int) round($this->tableCreditService->availableBalance($contextAttendance, true) * 100)
                : 0;
            $totalAvailableCreditCents = $availableLedgerCreditCents + $otherOpenPartialCents;

            if ($creditUsedCents > 0) {
                if (! $canHoldCredit) {
                    throw ValidationException::withMessages([
                        'methods' => 'Table credit can only be used at a table.',
                    ]);
                }

                if ($creditUsedCents - $totalAvailableCreditCents > 1) {
                    throw ValidationException::withMessages([
                        'methods' => 'There is not enough table credit for this payment.',
                    ]);
                }

                if ($creditUsedCents - $totalRemainingCents > 1) {
                    throw ValidationException::withMessages([
                        'methods' => 'Table credit cannot exceed the remaining amount.',
                    ]);
                }
            }

            $allCoveredByPrior = $totalRemainingCents <= 1 && $selectedAlreadyPaidCents > 0;

            if ($methodsTotalCents <= 0 && ! $allCoveredByPrior && $totalRemainingCents > 1) {
                throw ValidationException::withMessages([
                    'methods' => 'The sum of payment methods must be greater than zero.',
                ]);
            }

            $isPartialPayment = $totalRemainingCents > 1 && $methodsTotalCents + 1 < $totalRemainingCents;
            $surplusCents = $isPartialPayment ? 0 : max($methodsTotalCents - $totalRemainingCents, 0);
            $ledgerCreditUsedCents = min($creditUsedCents, $availableLedgerCreditCents);
            $tableRemainingBeforeCents = $totalRemainingCents + $otherOpenRemainingCents;

            $hasSettledTableTabs = $canHoldCredit && $contextAttendance->tableAttendancesForBilling()
                ->contains(fn (Attendance $tab): bool => ! $selectedIds->contains((string) $tab->id) && ($tab->status === AttendanceStatus::Closed || ($tab->payment?->isSettled() ?? false)));
            $hasPriorPaymentOnTable = $availableLedgerCreditCents > 1
                || $otherOpenPartialCents > 1
                || $selectedAlreadyPaidCents > 1
                || $hasSettledTableTabs;

            if ($availableLedgerCreditCents > 1 && $availableLedgerCreditCents >= $tableRemainingBeforeCents - 1 && $newTenderCents > 0) {
                throw ValidationException::withMessages([
                    'methods' => 'Table credit already covers the remaining table total. Use the available credit instead of adding more.',
                ]);
            }

            if ($hasPriorPaymentOnTable && $hasOtherOpenTabs && $surplusCents > 1) {
                $creditAfterCents = ($availableLedgerCreditCents - $ledgerCreditUsedCents) + $surplusCents;

                if ($creditAfterCents > $otherOpenRemainingCents + 1) {
                    throw ValidationException::withMessages([
                        'methods' => 'Table credit cannot exceed the remaining table total. Only the first payment can leave excess credit.',
                    ]);
                }
            }

            // Deduct surplus (cash first, then other tender methods) to obtain net applied methods totaling $totalRemainingCents
            $changeToDeduct = $surplusCents;
            $deductedByIndex = [];

            foreach ($methods as $methodIndex => $method) {
                if ($changeToDeduct <= 0 || $method['type'] !== PaymentMethod::Cash->value) {
                    continue;
                }

                $deduct = min($method['amount_cents'], $changeToDeduct);
                $deductedByIndex[$methodIndex] = ($deductedByIndex[$methodIndex] ?? 0) + $deduct;
                $changeToDeduct -= $deduct;
            }

            foreach ($methods as $methodIndex => $method) {
                if (
                    $changeToDeduct <= 0
                    || $method['type'] === PaymentMethod::Cash->value
                    || $method['type'] === PaymentMethod::TableCredit->value
                ) {
                    continue;
                }

                $available = $method['amount_cents'] - ($deductedByIndex[$methodIndex] ?? 0);

                if ($available <= 0) {
                    continue;
                }

                $deduct = min($available, $changeToDeduct);
                $deductedByIndex[$methodIndex] = ($deductedByIndex[$methodIndex] ?? 0) + $deduct;
                $changeToDeduct -= $deduct;
            }

            $surplusAdjustments = [];
            $netMethods = $methods->map(function (array $method, int $methodIndex) use ($deductedByIndex, &$surplusAdjustments): array {
                $deducted = $deductedByIndex[$methodIndex] ?? 0;

                if ($deducted > 0) {
                    $surplusAdjustments[] = [
                        'type' => $method['type'],
                        'cents' => $deducted,
                        'notes' => $method['notes'] ?? null,
                    ];
                }

                return [
                    ...$method,
                    'applied_cents' => $method['amount_cents'] - $deducted,
                ];
            })->filter(fn (array $method): bool => $method['applied_cents'] > 0)->values();

            $allocatedByTab = $this->allocateMethodsAcrossTabs($tabSpecs, $netMethods, $isPartialPayment);

            $creditToIssueCents = (! $isPartialPayment && $hasOtherOpenTabs)
                ? ($surplusCents + $selectedPriorSurplusCents)
                : 0;
            $leftoverLedgerOnCloseCents = (! $isPartialPayment && ! $hasOtherOpenTabs)
                ? max($availableLedgerCreditCents - $ledgerCreditUsedCents, 0)
                : 0;

            $payments = collect();
            $lastIndex = count($tabSpecs) - 1;
            $remainingLedgerToConsumeCents = $ledgerCreditUsedCents;

            foreach ($tabSpecs as $index => $spec) {
                /** @var Attendance $target */
                $target = $spec['attendance'];
                /** @var Payment|null $existingPayment */
                $existingPayment = $spec['existing'];
                $totals = $spec['totals'];
                $tabItems = $allocatedByTab[$index] ?? [];

                // For partial payments across multiple tabs, skip untouched tabs that received 0 cents and had no prior payment
                if ($isPartialPayment && empty($tabItems) && $existingPayment === null) {
                    continue;
                }

                $tabChangeCents = (! $isPartialPayment && ! $hasOtherOpenTabs)
                    ? (int) round($spec['prior_surplus'] * 100)
                    : 0;

                if ($index === $lastIndex && ! $isPartialPayment && ! $hasOtherOpenTabs) {
                    $tabChangeCents += $surplusCents + $leftoverLedgerOnCloseCents;
                }

                $paymentAttributes = [
                    'items_total' => $totals['items_total'],
                    'cover_charge_total' => $totals['cover_charge_total'],
                    'service_fee_total' => $totals['service_fee_total'],
                    'delivery_fee_total' => $totals['delivery_fee_total'],
                    'discount_amount' => $totals['discount_amount'] ?? 0,
                    'discount_reason' => $spec['discount_reason'] ?? null,
                    'grand_total' => $totals['grand_total'],
                    'change_amount' => round($tabChangeCents / 100, 2),
                    'party_size' => $spec['party_size'],
                    'apply_cover' => $applyCover,
                    'apply_service_fee' => $applyServiceFee,
                    'cover_quantities' => $spec['cover_quantities'],
                ];

                if ($existingPayment !== null) {
                    $existingPayment->update([
                        ...$paymentAttributes,
                        'created_by' => $request->user()->id,
                    ]);
                    $payment = $existingPayment;
                } else {
                    $payment = Payment::create([
                        ...$paymentAttributes,
                        'attendance_id' => $target->id,
                        'created_by' => $request->user()->id,
                    ]);
                }

                // Add surplus back to the last tab's matching tender line(s) so tendered totals match amount received
                if ($index === $lastIndex && ! $isPartialPayment && ! empty($surplusAdjustments)) {
                    foreach ($surplusAdjustments as $adjustment) {
                        $matchedIdx = null;
                        foreach ($tabItems as $itemIndex => $itemRow) {
                            if ($itemRow['type'] === $adjustment['type']) {
                                $matchedIdx = $itemIndex;
                                break;
                            }
                        }

                        if ($matchedIdx !== null) {
                            $tabItems[$matchedIdx]['cents'] += $adjustment['cents'];
                        } else {
                            $tabItems[] = $adjustment;
                        }
                    }
                }

                foreach ($tabItems as $itemRow) {
                    if ($itemRow['cents'] <= 0) {
                        continue;
                    }

                    $amount = round($itemRow['cents'] / 100, 2);

                    if ($itemRow['type'] === PaymentMethod::TableCredit->value) {
                        $fromLedgerCents = min($itemRow['cents'], $remainingLedgerToConsumeCents);
                        $fromPartialCents = $itemRow['cents'] - $fromLedgerCents;

                        if ($fromLedgerCents > 0) {
                            $fromLedger = round($fromLedgerCents / 100, 2);
                            $payment->paymentItems()->create([
                                'method' => PaymentMethod::TableCredit->value,
                                'amount' => $fromLedger,
                                'notes' => $itemRow['notes'] ?? null,
                            ]);
                            $this->tableCreditService->consume($target, $payment, $fromLedger, $request->user()->id);
                            $remainingLedgerToConsumeCents -= $fromLedgerCents;
                        }

                        if ($fromPartialCents > 0) {
                            $fromPartial = round($fromPartialCents / 100, 2);
                            $transferred = $this->tableCreditService->transferFromOpenPartials(
                                $contextAttendance,
                                $payment,
                                $fromPartial,
                                $selectedIds->all(),
                            );

                            if ($fromPartial - $transferred > 0.01) {
                                throw ValidationException::withMessages([
                                    'methods' => 'There is not enough table credit for this payment.',
                                ]);
                            }
                        }

                        continue;
                    }

                    $payment->paymentItems()->create([
                        'method' => $itemRow['type'],
                        'amount' => $amount,
                        'notes' => $itemRow['notes'] ?? null,
                    ]);
                }

                if ($index === $lastIndex && $creditToIssueCents > 1) {
                    $this->tableCreditService->issue($target, $payment, round($creditToIssueCents / 100, 2), $request->user()->id);
                }

                if ($index === $lastIndex && $leftoverLedgerOnCloseCents > 1) {
                    $this->tableCreditService->consume($target, $payment, round($leftoverLedgerOnCloseCents / 100, 2), $request->user()->id);
                }

                $target->update(['party_size' => $spec['party_size']]);

                if (! $isPartialPayment) {
                    $this->closeAttendanceAction->execute($target->fresh(), false);
                }

                $payments->push($payment->fresh('paymentItems'));
            }

            return $payments;
        });
    }

    /**
     * Allocate net applied payment method lines proportionally across selected tabs
     * using exact integer-cent distribution so every tab's items sum to its exact due amount.
     *
     * @param  list<array<string, mixed>>  $tabSpecs
     * @param  Collection<int, array<string, mixed>>  $netMethods
     * @return array<int, list<array{type: string, cents: int, notes: ?string}>>
     */
    private function allocateMethodsAcrossTabs(array $tabSpecs, Collection $netMethods, bool $isPartial = false): array
    {
        $result = [];
        $tabCount = count($tabSpecs);

        for ($i = 0; $i < $tabCount; $i++) {
            $result[$i] = [];
        }

        if ($netMethods->isEmpty() || $tabCount === 0) {
            return $result;
        }

        $remainingByTab = [];
        foreach ($tabSpecs as $i => $spec) {
            $remainingByTab[$i] = (int) $spec['remaining_cents'];
        }

        $totalRemaining = array_sum($remainingByTab);

        if ($totalRemaining <= 0) {
            return $result;
        }

        $methodList = $netMethods->values()->all();
        $methodCount = count($methodList);

        foreach ($methodList as $mIndex => $method) {
            $methodCents = (int) $method['applied_cents'];

            if ($methodCents <= 0) {
                continue;
            }

            $isLastMethod = $mIndex === $methodCount - 1;
            $currentTotalRemaining = array_sum($remainingByTab);

            if ($currentTotalRemaining <= 0) {
                break;
            }

            if ($isLastMethod && ! $isPartial) {
                // Last method absorbs each tab's exact remaining cents
                foreach ($remainingByTab as $tabIdx => $rem) {
                    if ($rem <= 0) {
                        continue;
                    }

                    $take = min($rem, $methodCents);
                    $result[$tabIdx][] = [
                        'type' => $method['type'],
                        'cents' => $take,
                        'notes' => $method['notes'] ?? null,
                    ];
                    $remainingByTab[$tabIdx] -= $take;
                    $methodCents -= $take;
                }

                continue;
            }

            // Proportional largest-remainder distribution capped by each tab's remaining cents
            $allocations = [];
            $remainders = [];
            $allocatedSum = 0;

            foreach ($remainingByTab as $tabIdx => $rem) {
                if ($rem <= 0) {
                    $allocations[$tabIdx] = 0;
                    $remainders[$tabIdx] = 0.0;

                    continue;
                }

                $exact = ($methodCents * $rem) / $currentTotalRemaining;
                $floored = min($rem, (int) floor($exact));
                $allocations[$tabIdx] = $floored;
                $remainders[$tabIdx] = $exact - $floored;
                $allocatedSum += $floored;
            }

            $leftover = $methodCents - $allocatedSum;

            if ($leftover > 0) {
                arsort($remainders);
                foreach (array_keys($remainders) as $tabIdx) {
                    if ($leftover <= 0) {
                        break;
                    }

                    if ($allocations[$tabIdx] < $remainingByTab[$tabIdx]) {
                        $allocations[$tabIdx]++;
                        $leftover--;
                    }
                }
            }

            foreach ($allocations as $tabIdx => $cents) {
                if ($cents <= 0) {
                    continue;
                }

                $result[$tabIdx][] = [
                    'type' => $method['type'],
                    'cents' => $cents,
                    'notes' => $method['notes'] ?? null,
                ];
                $remainingByTab[$tabIdx] -= $cents;
            }
        }

        return $result;
    }

    /**
     * Grava o documento do consumidor via model/mutator antes de fechar a comanda (D3).
     *
     * @param  iterable<int, Attendance>  $atendimentos
     */
    private function aplicarDocumentoConsumidor(iterable $atendimentos, ?string $documento): void
    {
        if ($documento === null || trim($documento) === '') {
            return;
        }

        foreach ($atendimentos as $atendimento) {
            if (! $atendimento instanceof Attendance) {
                continue;
            }

            $atendimento->customer_document = $documento;
            $atendimento->save();
        }
    }

    /**
     * @return Collection<int, Attendance>
     */
    private function billAttendances(Attendance $attendance, string $scope): Collection
    {
        if ($scope === 'tab') {
            return collect([$attendance]);
        }

        return $attendance->openTableAttendances()
            ->load('payment.paymentItems')
            ->filter(fn (Attendance $companion): bool => ! ($companion->payment?->isSettled() ?? false))
            ->values();
    }
}
