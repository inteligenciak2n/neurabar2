<?php

namespace App\Services\Payment;

use App\Models\Orders\Attendance;
use App\Models\Payment\Payment;
use App\Models\Payment\TableCreditEntry;
use Illuminate\Support\Carbon;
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
