<?php

namespace App\Actions\Orders;

use App\Enums\AttendanceStatus;
use App\Events\Kitchen\OrderItemsCancelled;
use App\Events\Kitchen\OrderStatusUpdated;
use App\Models\Orders\Attendance;
use App\Models\Orders\AttendanceAuditLog;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Models\User;
use App\Services\Payment\PaymentService;
use App\Support\OperationalConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CorrectAttendanceAction
{
    public function __construct(private PaymentService $paymentService) {}

    /**
     * @param  array{
     *   action: string,
     *   item_ids: list<string>,
     *   target_attendance_id?: ?string,
     *   target_tab_id?: ?string,
     *   target_service_location_id?: ?string,
     *   reason?: ?string
     * }  $payload
     */
    public function execute(array $payload, ?string $userId = null): void
    {
        $venueId = app('tenant')->id;
        $action = (string) $payload['action'];
        $itemIds = array_values(array_unique(array_map('strval', $payload['item_ids'])));
        $reason = trim((string) ($payload['reason'] ?? ''));

        /** @var Collection<int, OrderItem> $items */
        $items = OrderItem::query()
            ->with([
                'order.attendance.serviceLocation:id,name',
                'order.attendance.tab:id,code',
                'order.items',
                'product:id,name',
                'combo:id,name',
                'modifiers:id,order_item_id,extra_price_snapshot',
            ])
            ->whereIn('id', $itemIds)
            ->get();

        if ($items->count() !== count($itemIds)) {
            throw ValidationException::withMessages([
                'item_ids' => 'One or more selected items could not be found.',
            ]);
        }

        foreach ($items as $item) {
            $attendance = $item->order?->attendance;

            if ($attendance === null || $attendance->venue_id !== $venueId) {
                throw ValidationException::withMessages([
                    'item_ids' => 'Order item does not belong to the current venue.',
                ]);
            }

            if ($attendance->status !== AttendanceStatus::Open) {
                throw ValidationException::withMessages([
                    'item_ids' => 'Cannot change items on a closed attendance.',
                ]);
            }
        }

        $cancelledOrderIds = [];
        $actorName = $userId !== null ? User::query()->whereKey($userId)->value('name') : null;
        $ordersToBroadcast = [];

        DB::connection(OperationalConnection::current())->transaction(function () use (
            $venueId,
            $action,
            $items,
            $payload,
            $reason,
            $userId,
            $actorName,
            &$ordersToBroadcast,
            &$cancelledOrderIds
        ): void {
            if ($action === 'cancel_items') {
                $this->assertPaidAmountsStayCovered($items);
                $cancelledOrderIds = $items->pluck('order_id')->map(fn ($id): string => (string) $id)->unique()->values()->all();
                $this->cancelItems($venueId, $items, $reason, $userId, $actorName);

                return;
            }

            if ($action === 'move_to_tab') {
                $destination = $this->resolveTargetTabAttendance(
                    $venueId,
                    $items,
                    $payload['target_attendance_id'] ?? null,
                    $payload['target_tab_id'] ?? null,
                    $userId,
                );

                $items = $this->itemsOutsideDestination($items, $destination);
                $this->assertPaidAmountsStayCovered($items, $destination);

                $destination->loadMissing(['tab:id,code', 'serviceLocation:id,name']);
                $fromLabel = $this->describeItemsOrigin($items, 'tab');
                $toLabel = $destination->tabLabel() !== null
                    ? 'Tab '.$destination->tabLabel()
                    : ($destination->serviceLocation?->name ?? 'Tab');

                $ordersToBroadcast = $this->moveItemsToAttendance($items, $destination, $reason);

                $count = $items->count();
                AttendanceAuditLog::create([
                    'venue_id' => $venueId,
                    'attendance_id' => $destination->id,
                    'event_type' => AttendanceAuditLog::TYPE_ITEMS_MOVED_TAB,
                    'summary' => $count === 1 ? '1 item moved' : "{$count} items moved",
                    'from_label' => $fromLabel,
                    'to_label' => $toLabel,
                    'reason' => $reason !== '' ? $reason : null,
                    'quantity' => (int) $items->sum('quantity'),
                    'performed_by' => $userId,
                    'performed_by_name' => $actorName,
                ]);

                return;
            }

            if ($action === 'move_to_table') {
                $ordersToBroadcast = $this->moveItemsToTable(
                    $venueId,
                    $items,
                    $payload['target_service_location_id'] ?? null,
                    $reason,
                    $userId,
                    $actorName,
                );
            }
        });

        foreach ($cancelledOrderIds as $orderId) {
            event(new OrderItemsCancelled($venueId, $orderId));
        }

        foreach ($ordersToBroadcast as $order) {
            $fresh = $order->fresh(['attendance']);
            if ($fresh !== null && $fresh->attendance !== null) {
                event(new OrderStatusUpdated($fresh));
            }
        }
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     */
    private function cancelItems(
        string $venueId,
        Collection $items,
        string $reason,
        ?string $userId,
        ?string $actorName,
    ): void {
        $affectedAttendances = collect();
        $affectedOrders = collect();

        foreach ($items as $item) {
            $attendance = $item->order?->attendance;
            if ($item->order !== null) {
                $affectedOrders->put((string) $item->order->id, $item->order);
                if ($attendance !== null) {
                    $affectedAttendances->put((string) $attendance->id, $attendance);
                }
            }

            $modifiersTotal = $item->modifiers->sum(fn ($modifier): float => (float) $modifier->extra_price_snapshot);
            $lineTotal = round(((float) $item->unit_price + $modifiersTotal) * (int) $item->quantity, 2);
            $itemName = $item->combo?->name ?? $item->product?->name ?? 'Item';
            $locationParts = array_filter([
                $attendance?->serviceLocation?->name,
                $attendance?->tabLabel() !== null ? 'Tab '.$attendance->tabLabel() : null,
            ]);

            AttendanceAuditLog::create([
                'venue_id' => $venueId,
                'attendance_id' => $attendance?->id,
                'event_type' => AttendanceAuditLog::TYPE_ITEM_CANCELLED,
                'location_label' => $locationParts !== [] ? implode(' · ', $locationParts) : null,
                'summary' => sprintf('%d× %s', (int) $item->quantity, $itemName),
                'reason' => $reason !== '' ? $reason : null,
                'amount' => $lineTotal,
                'quantity' => (int) $item->quantity,
                'performed_by' => $userId,
                'performed_by_name' => $actorName,
            ]);

            $item->delete();
        }

        foreach ($affectedOrders as $order) {
            if ($order->items()->doesntExist()) {
                $order->delete();
            }
        }

        if ($reason !== '') {
            foreach ($affectedAttendances as $attendance) {
                $this->appendNote($attendance, '[Cancellation] '.$reason);
            }
        }
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     */
    private function resolveTargetTabAttendance(
        string $venueId,
        Collection $items,
        ?string $targetAttendanceId,
        ?string $targetTabId,
        ?string $userId,
    ): Attendance {
        if ($targetAttendanceId !== null && $targetAttendanceId !== '') {
            $destination = Attendance::withoutGlobalScopes()
                ->where('id', $targetAttendanceId)
                ->where('venue_id', $venueId)
                ->where('status', AttendanceStatus::Open)
                ->first();

            if ($destination === null) {
                throw ValidationException::withMessages([
                    'target_attendance_id' => 'Target tab is not open.',
                ]);
            }

            return $destination;
        }

        if ($targetTabId === null || $targetTabId === '') {
            throw ValidationException::withMessages([
                'target_tab_id' => 'Select a destination tab.',
            ]);
        }

        $tab = Tab::query()
            ->where('id', $targetTabId)
            ->where('venue_id', $venueId)
            ->where('active', true)
            ->first();

        if ($tab === null) {
            throw ValidationException::withMessages([
                'target_tab_id' => 'Target tab was not found.',
            ]);
        }

        $existingOpen = Attendance::open()
            ->where('venue_id', $venueId)
            ->where('tab_id', $tab->id)
            ->first();

        if ($existingOpen !== null) {
            return $existingOpen;
        }

        $firstSource = $items->first()?->order?->attendance;
        $channelId = $firstSource?->attendance_channel_id
            ?? AttendanceChannel::withoutGlobalScopes()
                ->where('venue_id', $venueId)
                ->where('active', true)
                ->orderByDesc('requires_tab')
                ->orderBy('sort_order')
                ->value('id');

        return Attendance::create([
            'venue_id' => $venueId,
            'service_location_id' => $firstSource?->service_location_id,
            'attendance_channel_id' => $channelId,
            'tab_id' => $tab->id,
            'status' => AttendanceStatus::Open,
            'created_by' => $userId,
        ]);
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return list<Order>
     */
    private function moveItemsToTable(
        string $venueId,
        Collection $items,
        ?string $targetServiceLocationId,
        string $reason,
        ?string $userId,
        ?string $actorName,
    ): array {
        if ($targetServiceLocationId === null || $targetServiceLocationId === '') {
            throw ValidationException::withMessages([
                'target_service_location_id' => 'Select a destination table.',
            ]);
        }

        $targetLocation = ServiceLocation::withoutGlobalScopes()
            ->where('id', $targetServiceLocationId)
            ->where('venue_id', $venueId)
            ->where('active', true)
            ->first();

        if ($targetLocation === null) {
            throw ValidationException::withMessages([
                'target_service_location_id' => 'Destination table was not found.',
            ]);
        }

        $sourceAttendances = $items
            ->map(fn (OrderItem $item): ?Attendance => $item->order?->attendance)
            ->filter()
            ->unique('id')
            ->values();

        // If all items of a single tabbed attendance were selected and target table is empty,
        // move that tab directly to the new table without creating a redundant untabbed attendance.
        if ($sourceAttendances->count() === 1) {
            /** @var Attendance $singleSource */
            $singleSource = $sourceAttendances->first();
            $totalItemsOnSource = OrderItem::query()
                ->whereHas('order', fn ($q) => $q->where('attendance_id', $singleSource->id))
                ->count();

            $targetHasOpen = Attendance::open()
                ->where('venue_id', $venueId)
                ->where('service_location_id', $targetLocation->id)
                ->exists();

            if ($singleSource->hasTab() && ! $targetHasOpen && $items->count() === $totalItemsOnSource) {
                $previousTableName = $singleSource->serviceLocation?->name ?? 'No table';
                $singleSource->update(['service_location_id' => $targetLocation->id]);

                if ($reason !== '') {
                    $this->appendNote($singleSource, '[Correction] '.$reason);
                }

                $tabCode = $singleSource->tabLabel();
                AttendanceAuditLog::create([
                    'venue_id' => $venueId,
                    'attendance_id' => $singleSource->id,
                    'event_type' => AttendanceAuditLog::TYPE_TAB_TABLE_CHANGED,
                    'summary' => $tabCode !== null ? "Tab {$tabCode} changed table" : 'Attendance changed table',
                    'from_label' => $previousTableName,
                    'to_label' => $targetLocation->name,
                    'reason' => $reason !== '' ? $reason : null,
                    'quantity' => (int) $items->sum('quantity'),
                    'performed_by' => $userId,
                    'performed_by_name' => $actorName,
                ]);

                return $singleSource->orders()->get()->all();
            }
        }

        $destination = Attendance::open()
            ->where('venue_id', $venueId)
            ->where('service_location_id', $targetLocation->id)
            ->orderBy('created_at')
            ->first();

        if ($destination === null) {
            $firstSource = $sourceAttendances->first();
            $channelId = $targetLocation->default_attendance_channel_id
                ?? AttendanceChannel::withoutGlobalScopes()
                    ->where('venue_id', $venueId)
                    ->where('active', true)
                    ->where('uses_service_location', true)
                    ->orderBy('requires_tab')
                    ->orderBy('sort_order')
                    ->value('id')
                ?? $firstSource?->attendance_channel_id;

            $destination = Attendance::create([
                'venue_id' => $venueId,
                'service_location_id' => $targetLocation->id,
                'attendance_channel_id' => $channelId,
                'status' => AttendanceStatus::Open,
                'created_by' => $userId,
            ]);
        }

        $items = $this->itemsOutsideDestination($items, $destination);
        $this->assertPaidAmountsStayCovered($items, $destination);

        $fromLabel = $this->describeItemsOrigin($items, 'table');
        $orders = $this->moveItemsToAttendance($items, $destination, $reason);

        $count = $items->count();
        AttendanceAuditLog::create([
            'venue_id' => $venueId,
            'attendance_id' => $destination->id,
            'event_type' => AttendanceAuditLog::TYPE_ITEMS_MOVED_TABLE,
            'summary' => $count === 1 ? '1 item moved' : "{$count} items moved",
            'from_label' => $fromLabel,
            'to_label' => $targetLocation->name,
            'reason' => $reason !== '' ? $reason : null,
            'quantity' => (int) $items->sum('quantity'),
            'performed_by' => $userId,
            'performed_by_name' => $actorName,
        ]);

        return $orders;
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     */
    private function describeItemsOrigin(Collection $items, string $mode): string
    {
        $labels = $items
            ->map(function (OrderItem $item) use ($mode): ?string {
                $attendance = $item->order?->attendance;
                if ($attendance === null) {
                    return null;
                }

                if ($mode === 'table') {
                    return $attendance->serviceLocation?->name ?? 'No table';
                }

                return $attendance->tabLabel() !== null
                    ? 'Tab '.$attendance->tabLabel()
                    : ($attendance->serviceLocation?->name ?? 'Attendance');
            })
            ->filter()
            ->unique()
            ->values();

        if ($labels->isEmpty()) {
            return 'Attendance';
        }

        return $labels->implode(', ');
    }

    /**
     * Moves selected items to the destination attendance while preserving each item's
     * preparation status and timestamps so kitchen preparation continues uninterrupted.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return list<Order>
     */
    private function moveItemsToAttendance(Collection $items, Attendance $destination, string $reason): array
    {
        $nextNumber = (int) Order::query()
            ->where('attendance_id', $destination->id)
            ->max('order_number');

        $groupedByOrder = $items->groupBy('order_id');
        $touchedOrders = [];

        foreach ($groupedByOrder as $orderItems) {
            /** @var Order $sourceOrder */
            $sourceOrder = $orderItems->first()->order;

            if ((string) $sourceOrder->attendance_id === (string) $destination->id) {
                continue;
            }

            $allOrderItemsCount = $sourceOrder->items()->count();

            if ($orderItems->count() === $allOrderItemsCount) {
                $nextNumber++;
                $sourceOrder->update([
                    'attendance_id' => $destination->id,
                    'order_number' => $nextNumber,
                ]);
                $touchedOrders[] = $sourceOrder;

                continue;
            }

            $nextNumber++;
            $splitOrder = Order::create([
                'attendance_id' => $destination->id,
                'order_number' => $nextNumber,
                'status' => $sourceOrder->status,
                'notes' => $sourceOrder->notes,
                'delivered_at' => $sourceOrder->delivered_at,
                'nudged_at' => $sourceOrder->nudged_at,
                'created_by' => $sourceOrder->created_by,
            ]);

            foreach ($orderItems as $item) {
                $item->update(['order_id' => $splitOrder->id]);
            }

            if ($sourceOrder->items()->doesntExist()) {
                $sourceOrder->delete();
            }

            $touchedOrders[] = $splitOrder;
        }

        if ($reason !== '') {
            $this->appendNote($destination, '[Correction] '.$reason);
        }

        return $touchedOrders;
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return Collection<int, OrderItem>
     */
    private function itemsOutsideDestination(Collection $items, Attendance $destination): Collection
    {
        $movable = $items
            ->filter(fn (OrderItem $item): bool => (string) $item->order?->attendance_id !== (string) $destination->id)
            ->values();

        if ($movable->isEmpty()) {
            throw ValidationException::withMessages([
                'item_ids' => 'The selected items are already on the destination.',
            ]);
        }

        return $movable;
    }

    /**
     * Blocks removals that would leave the amount already paid above the new total of the source table/tab.
     * When a destination is given, items that stay within the same table do not reduce its total.
     *
     * @param  Collection<int, OrderItem>  $items
     */
    private function assertPaidAmountsStayCovered(Collection $items, ?Attendance $destination = null): void
    {
        $removedByGroup = [];

        foreach ($items as $item) {
            $source = $item->order?->attendance;

            if ($source === null) {
                continue;
            }

            if (
                $destination !== null
                && $source->service_location_id !== null
                && (string) $source->service_location_id === (string) $destination->service_location_id
            ) {
                continue;
            }

            $modifiersTotal = $item->modifiers->sum(fn ($modifier): float => (float) $modifier->extra_price_snapshot);
            $key = (string) ($source->service_location_id ?? $source->id);
            $removedByGroup[$key]['attendance'] = $source;
            $removedByGroup[$key]['total'] = ($removedByGroup[$key]['total'] ?? 0.0)
                + ((float) $item->unit_price + $modifiersTotal) * (int) $item->quantity;
        }

        foreach ($removedByGroup as $group) {
            if ($this->paymentService->removalWouldUnderpay($group['attendance'], round($group['total'], 2))) {
                throw ValidationException::withMessages([
                    'item_ids' => 'Cannot remove these items: the amount already paid exceeds the new total.',
                ]);
            }
        }
    }

    private function appendNote(Attendance $attendance, string $line): void
    {
        $existing = trim((string) ($attendance->notes ?? ''));
        $updated = $existing === '' ? $line : $existing."\n".$line;
        $attendance->update(['notes' => mb_substr($updated, 0, 1000)]);
    }
}
