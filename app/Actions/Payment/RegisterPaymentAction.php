<?php

namespace App\Actions\Payment;

use App\Actions\Orders\CloseAttendanceAction;
use App\Enums\AttendanceStatus;
use App\Enums\PaymentMethod;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Models\Orders\Attendance;
use App\Models\Payment\Payment;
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
        $applyCover = $request->has('apply_cover') ? $request->boolean('apply_cover') : true;
        $applyServiceFee = $request->has('apply_service_fee') ? $request->boolean('apply_service_fee') : true;
        $partySize = isset($validated['party_size']) ? (int) $validated['party_size'] : (int) $attendance->party_size;
        $coverQuantities = $applyCover ? ($validated['cover_quantities'] ?? []) : [];
        $scope = $validated['scope'] ?? 'table';
        $billAttendances = $this->billAttendances($attendance, $scope);
        $totals = $this->paymentService->calculateTotal(
            $attendance,
            $partySize,
            0.0,
            $coverQuantities,
            $applyCover,
            $applyServiceFee,
            $billAttendances,
        );
        $methods = collect($validated['methods']);
        $tendered = round($methods
            ->reject(fn ($method): bool => ($method['type'] ?? '') === PaymentMethod::TableCredit->value)
            ->sum(fn ($method): float => (float) $method['amount']), 2);
        $creditUsed = round($methods
            ->filter(fn ($method): bool => ($method['type'] ?? '') === PaymentMethod::TableCredit->value)
            ->sum(fn ($method): float => (float) $method['amount']), 2);
        $methodsTotal = round($tendered + $creditUsed, 2);
        $alreadyPaid = $existing?->paidAmount() ?? 0.0;
        $remaining = round($totals['grand_total'] - $alreadyPaid, 2);
        $availableCredit = $this->tableCreditService->availableBalance($attendance);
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

            if ($creditUsed - $remaining > 0.01) {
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

        if ($methodsTotal <= 0.009) {
            throw ValidationException::withMessages([
                'methods' => 'The sum of payment methods must be greater than zero.',
            ]);
        }

        $payment = DB::connection(OperationalConnection::current())->transaction(function () use (
            $attendance,
            $existing,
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
        ): Payment {
            $paymentAttributes = [
                'items_total' => $totals['items_total'],
                'cover_charge_total' => $totals['cover_charge_total'],
                'service_fee_total' => $totals['service_fee_total'],
                'delivery_fee_total' => $totals['delivery_fee_total'],
                'grand_total' => $totals['grand_total'],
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

            foreach ($validated['methods'] as $methodData) {
                $payment->paymentItems()->create([
                    'method' => $methodData['type'],
                    'amount' => $methodData['amount'],
                    'notes' => $methodData['notes'] ?? null,
                ]);
            }

            $attendance->update(['party_size' => $partySize]);

            if ($creditUsed > 0.01) {
                $this->tableCreditService->consume($attendance, $payment, $creditUsed, $request->user()->id);
            }

            if ($overpay > 0.01) {
                $this->tableCreditService->issue($attendance, $payment, $overpay, $request->user()->id);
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
