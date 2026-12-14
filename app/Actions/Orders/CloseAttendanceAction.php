<?php

namespace App\Actions\Orders;

use App\Enums\AttendanceStatus;
use App\Models\Orders\Attendance;
use Illuminate\Validation\ValidationException;

class CloseAttendanceAction
{
    public function execute(Attendance $attendance, bool $requirePayment = true): Attendance
    {
        if ($attendance->status !== AttendanceStatus::Open) {
            throw ValidationException::withMessages([
                'attendance' => 'Only open attendances can be closed.',
            ]);
        }

        if ($requirePayment && ! $attendance->payment()->exists()) {
            throw ValidationException::withMessages([
                'payment' => 'A payment must be registered before closing the attendance.',
            ]);
        }

        if ($requirePayment) {
            $this->assertTableHasNoUnlinkedItems($attendance);
        }

        $attendance->update([
            'status' => AttendanceStatus::Closed,
            'closed_at' => now(),
            // reset the claim so the next guest at this location can be picked up by anyone.
            'claimed_by_user_id' => null,
        ]);

        return $attendance->fresh();
    }

    public function assertTableHasNoUnlinkedItems(Attendance $attendance): void
    {
        if ($attendance->service_location_id === null) {
            return;
        }

        $hasUnlinkedItems = Attendance::query()
            ->open()
            ->where('venue_id', $attendance->venue_id)
            ->where('service_location_id', $attendance->service_location_id)
            ->needingTabLink()
            ->whereHas('orders.items')
            ->exists();

        if ($hasUnlinkedItems) {
            throw ValidationException::withMessages([
                'attendance' => 'Link a tab before closing this table.',
            ]);
        }
    }
}
