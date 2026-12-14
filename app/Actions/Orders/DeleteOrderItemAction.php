<?php

namespace App\Actions\Orders;

use App\Enums\AttendanceStatus;
use App\Events\Kitchen\OrderItemsCancelled;
use App\Models\Orders\AttendanceAuditLog;
use App\Models\Orders\OrderItem;
use App\Services\Payment\PaymentService;
use App\Support\OperationalConnection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteOrderItemAction
{
    public function __construct(private PaymentService $paymentService) {}

    public function execute(OrderItem $item): void
    {
        $item->loadMissing([
            'order.attendance.serviceLocation:id,name',
            'order.attendance.tab:id,code',
            'product:id,name',
            'combo:id,name',
            'modifiers:id,order_item_id,extra_price_snapshot',
        ]);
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

        $actor = Auth::user();
        $modifiersTotal = $item->modifiers->sum(fn ($modifier): float => (float) $modifier->extra_price_snapshot);
        $lineTotal = round(((float) $item->unit_price + $modifiersTotal) * (int) $item->quantity, 2);
        $itemName = $item->combo?->name ?? $item->product?->name ?? 'Item';
        $locationParts = array_filter([
            $attendance->serviceLocation?->name,
            $attendance->tabLabel() !== null ? 'Tab '.$attendance->tabLabel() : null,
        ]);

        $orderId = (string) $item->order_id;

        DB::connection(OperationalConnection::current())->transaction(function () use ($item, $attendance, $actor, $lineTotal, $itemName, $locationParts): void {
            if ($this->paymentService->removalWouldUnderpay($attendance, $lineTotal)) {
                throw ValidationException::withMessages([
                    'item' => 'Cannot remove this item: the amount already paid exceeds the new total.',
                ]);
            }

            AttendanceAuditLog::create([
                'venue_id' => $attendance->venue_id,
                'attendance_id' => $attendance->id,
                'event_type' => AttendanceAuditLog::TYPE_ITEM_CANCELLED,
                'location_label' => $locationParts !== [] ? implode(' · ', $locationParts) : null,
                'summary' => sprintf('%d× %s', (int) $item->quantity, $itemName),
                'amount' => $lineTotal,
                'quantity' => (int) $item->quantity,
                'performed_by' => $actor?->id,
                'performed_by_name' => $actor?->name,
            ]);

            $order = $item->order;
            $item->delete();

            if ($order !== null && $order->items()->doesntExist()) {
                $order->delete();
            }
        });

        event(new OrderItemsCancelled($attendance->venue_id, $orderId));
    }
}
