<?php

namespace App\Actions\Orders;

use App\Enums\AttendanceStatus;
use App\Models\Orders\OrderItem;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteOrderItemAction
{
    public function execute(OrderItem $item): void
    {
        $item->loadMissing('order.attendance');
        $attendance = $item->order?->attendance;

        if ($attendance === null || $attendance->venue_id !== app('tenant')->id) {
            throw ValidationException::withMessages([
                'item' => 'Order item does not belong to the current venue.',
            ]);
        }

        if ($attendance->status !== AttendanceStatus::Open) {
            throw ValidationException::withMessages([
                'item' => 'Cannot change items on a closed attendance.',
            ]);
        }

        DB::connection(OperationalConnection::current())->transaction(function () use ($item): void {
            $order = $item->order;
            $item->delete();

            if ($order !== null && $order->items()->doesntExist()) {
                $order->delete();
            }
        });
    }
}
