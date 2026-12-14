<?php

namespace App\Services\Payment;

use App\Models\Orders\Attendance;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentItem;
use App\Models\Payment\TableCreditEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TableCreditService
{
    public function availableBalance(Attendance $attendance, bool $lock = false): float
    {
        if ($attendance->service_location_id === null) {
            return 0.0;
        }

        $query = TableCreditEntry::query()
            ->where('venue_id', $attendance->venue_id)
            ->where('service_location_id', $attendance->service_location_id)
            ->where('created_at', '>=', $this->sessionStartedAt($attendance));

        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = $query->get(['type', 'amount']);
        $issued = (float) $rows->where('type', TableCreditEntry::TYPE_ISSUED)->sum('amount');
        $consumed = (float) $rows->where('type', TableCreditEntry::TYPE_CONSUMED)->sum('amount');

        return round(max($issued - $consumed, 0), 2);
    }

    public function issue(Attendance $attendance, Payment $payment, float $amount, ?string $createdBy): TableCreditEntry
    {
        $this->assertCanHoldCredit($attendance);

        $amount = round($amount, 2);

        if ($amount <= 0.01) {
            throw ValidationException::withMessages([
                'methods' => 'Table credit must be greater than zero.',
            ]);
        }

        return TableCreditEntry::create([
            'venue_id' => $attendance->venue_id,
            'service_location_id' => $attendance->service_location_id,
            'attendance_id' => $attendance->id,
            'payment_id' => $payment->id,
            'type' => TableCreditEntry::TYPE_ISSUED,
            'amount' => $amount,
            'created_by' => $createdBy,
        ]);
    }

    public function consume(Attendance $attendance, Payment $payment, float $amount, ?string $createdBy): TableCreditEntry
    {
        $this->assertCanHoldCredit($attendance);

        $amount = round($amount, 2);
        $available = $this->availableBalance($attendance, true);

        if ($amount - $available > 0.01) {
            throw ValidationException::withMessages([
                'methods' => 'There is not enough table credit for this payment.',
            ]);
        }

        return TableCreditEntry::create([
            'venue_id' => $attendance->venue_id,
            'service_location_id' => $attendance->service_location_id,
            'attendance_id' => $attendance->id,
            'payment_id' => $payment->id,
            'type' => TableCreditEntry::TYPE_CONSUMED,
            'amount' => $amount,
            'created_by' => $createdBy,
        ]);
    }

    /**
     * @param  string|list<string>|null  $excludeAttendanceIds
     * @return Collection<int, Payment>
     */
    public function openTablePartialPayments(Attendance $attendance, string|array|null $excludeAttendanceIds = null): Collection
    {
        if ($attendance->service_location_id === null) {
            return collect();
        }

        $excluded = $excludeAttendanceIds === null
            ? []
            : array_map('strval', is_array($excludeAttendanceIds) ? $excludeAttendanceIds : [$excludeAttendanceIds]);

        return $attendance->openTableAttendances()
            ->when(
                $excluded !== [],
                fn (Collection $rows): Collection => $rows->reject(
                    fn (Attendance $open): bool => in_array((string) $open->id, $excluded, true),
                ),
            )
            ->load('payment.paymentItems')
            ->map(fn (Attendance $open): ?Payment => $open->payment)
            ->filter(fn (?Payment $payment): bool => $payment !== null && ! $payment->isSettled() && $payment->paidAmount() > 0.009)
            ->values();
    }

    /**
     * @param  string|list<string>|null  $excludeAttendanceIds
     */
    public function sharedPartialBalance(Attendance $attendance, string|array|null $excludeAttendanceIds = null): float
    {
        return round(
            (float) $this->openTablePartialPayments($attendance, $excludeAttendanceIds)
                ->sum(fn (Payment $payment): float => $payment->paidAmount()),
            2,
        );
    }

    /**
     * @param  string|list<string>|null  $excludeAttendanceIds
     */
    public function transferFromOpenPartials(
        Attendance $attendance,
        Payment $targetPayment,
        float $amount,
        string|array|null $excludeAttendanceIds = null,
    ): float {
        $this->assertCanHoldCredit($attendance);

        $remaining = round($amount, 2);

        if ($remaining <= 0.009) {
            return 0.0;
        }

        $transferred = 0.0;
        $partials = $this->openTablePartialPayments($attendance, $excludeAttendanceIds);

        foreach ($partials as $partialPayment) {
            if ($remaining <= 0.009) {
                break;
            }

            $items = PaymentItem::query()
                ->where('payment_id', $partialPayment->id)
                ->orderBy('created_at')
                ->lockForUpdate()
                ->get();

            foreach ($items as $item) {
                if ($remaining <= 0.009) {
                    break;
                }

                $itemAmount = round((float) $item->amount, 2);

                if ($itemAmount <= 0.009) {
                    continue;
                }

                $take = round(min($itemAmount, $remaining), 2);

                $targetPayment->paymentItems()->create([
                    'method' => $item->method,
                    'amount' => $take,
                    'notes' => $item->notes,
                ]);

                $left = round($itemAmount - $take, 2);

                if ($left <= 0.009) {
                    $item->delete();
                } else {
                    $item->update(['amount' => $left]);
                }

                $remaining = round($remaining - $take, 2);
                $transferred = round($transferred + $take, 2);
            }

            if (! $partialPayment->paymentItems()->exists()) {
                $partialPayment->delete();
            }
        }

        return $transferred;
    }

    private function assertCanHoldCredit(Attendance $attendance): void
    {
        if ($attendance->service_location_id === null) {
            throw ValidationException::withMessages([
                'methods' => 'Table credit can only be used at a table.',
            ]);
        }
    }

    private function sessionStartedAt(Attendance $attendance): Carbon
    {
        $oldestOpen = Attendance::query()
            ->open()
            ->where('venue_id', $attendance->venue_id)
            ->where('service_location_id', $attendance->service_location_id)
            ->min('created_at');

        if ($oldestOpen) {
            return Carbon::parse($oldestOpen);
        }

        return $attendance->created_at?->copy() ?? now();
    }
}
