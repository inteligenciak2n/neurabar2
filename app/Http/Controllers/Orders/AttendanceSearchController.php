<?php

namespace App\Http\Controllers\Orders;

use App\Enums\AttendanceStatus;
use App\Enums\OrderStatus;
use App\Events\Kitchen\OrderStatusUpdated;
use App\Http\Controllers\Controller;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\PreparationStatus;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Services\Payment\TableCreditService;
use App\Support\OperationalConnection;
use App\Support\VenueOperationConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceSearchController extends Controller
{
    public function index(Request $request, TableCreditService $tableCreditService): Response
    {
        $venue = app('tenant');

        $openAttendances = Attendance::open()
            ->with([
                'attendanceChannel:id,name,requires_tab',
                'tab:id,code',
                'serviceLocation:id,name',
                'createdBy:id,name',
                'claimedBy:id,name',
                'payment.paymentItems',
                'orders' => fn ($q) => $q->latest(),
                'orders.createdBy:id,name',
                'orders.items.product:id,name,kitchen_station_id',
                'orders.items.product.kitchenStation:id,name',
                'orders.items.combo:id,name',
                'orders.items.modifiers:id,order_item_id,extra_price_snapshot',
                'orders.items.preparationStatus:id,name,is_initial,is_final,sort_order',
            ])
            ->latest()
            ->get();

        $tableCredits = [];
        $formattedAttendances = [];
        $orderCards = [];

        foreach ($openAttendances as $attendance) {
            if ($attendance->service_location_id !== null && ! array_key_exists((string) $attendance->service_location_id, $tableCredits)) {
                $balance = $tableCreditService->availableBalance($attendance);
                if ($balance > 0.009) {
                    $tableCredits[(string) $attendance->service_location_id] = round($balance, 2);
                }
            }

            $itemsCount = 0;
            $consumptionTotal = 0.0;

            foreach ($attendance->orders as $order) {
                foreach ($order->items as $item) {
                    $itemsCount += (int) $item->quantity;
                    $modifiersTotal = $item->modifiers->sum(fn ($modifier): float => (float) $modifier->extra_price_snapshot);
                    $consumptionTotal += ((float) $item->unit_price + $modifiersTotal) * (int) $item->quantity;
                }

                foreach ($this->buildOrderStationCards($attendance, $order) as $card) {
                    $orderCards[] = $card;
                }
            }

            $consumptionTotal = round($consumptionTotal, 2);
            $paidAmount = round((float) ($attendance->payment?->paidAmount() ?? 0.0), 2);
            $remainingAmount = round(max($consumptionTotal - $paidAmount, 0), 2);
            $paymentStatus = $paidAmount > 0.009
                ? ($remainingAmount <= 0.009 && $consumptionTotal > 0 ? 'paid' : 'partial')
                : 'open';

            $formattedAttendances[] = [
                'id' => $attendance->id,
                'code' => $attendance->code,
                'tab_id' => $attendance->tab_id,
                'tab_code' => $attendance->tabLabel(),
                'service_location_id' => $attendance->service_location_id,
                'service_location_name' => $attendance->serviceLocation?->name,
                'attendance_channel_id' => $attendance->attendance_channel_id,
                'channel_name' => $attendance->attendanceChannel?->name,
                'customer_identifier' => $attendance->customer_identifier,
                'waiter_name' => $attendance->claimedBy?->name ?? $attendance->createdBy?->name,
                'created_at' => $attendance->created_at?->toIso8601String(),
                'items_count' => $itemsCount,
                'consumption_total' => $consumptionTotal,
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'payment_status' => $paymentStatus,
            ];
        }

        usort($orderCards, static fn (array $a, array $b): int => ($b['order_number'] <=> $a['order_number']));

        $recentClosedAttendances = Attendance::query()
            ->where('status', AttendanceStatus::Closed)
            ->where(function ($query): void {
                $query->whereNotNull('tab_id')->orWhereNotNull('code');
            })
            ->where('updated_at', '>=', now()->subDays(14))
            ->with(['tab:id,code', 'serviceLocation:id,name'])
            ->latest('closed_at')
            ->latest('updated_at')
            ->limit(100)
            ->get()
            ->map(fn (Attendance $attendance): array => [
                'id' => $attendance->id,
                'tab_code' => $attendance->tabLabel(),
                'service_location_name' => $attendance->serviceLocation?->name,
                'closed_at' => ($attendance->closed_at ?? $attendance->updated_at)?->toIso8601String(),
            ])
            ->filter(fn (array $row): bool => $row['tab_code'] !== null)
            ->values();

        $serviceLocations = ServiceLocation::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->orderByRaw('length(name), name')
            ->get(['id', 'name', 'default_attendance_channel_id']);

        $channels = AttendanceChannel::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'requires_tab', 'uses_service_location']);

        $allActiveTabs = Tab::query()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->orderByRaw('length(code), code')
            ->get(['id', 'code']);

        $opConfig = VenueOperationConfig::forVenue(
            venueId: $venue->id,
            channels: $channels,
            serviceLocations: $serviceLocations,
            tabs: $allActiveTabs,
            openAttendances: $openAttendances,
        );

        if (! $opConfig->tabsEnabled) {
            $channels->each(fn (AttendanceChannel $ch) => $ch->setAttribute('requires_tab', false));
        }

        $tabs = $opConfig->tabsEnabled ? $allActiveTabs : collect();
        $usesTabs = $opConfig->usesTabs;
        $usesTables = $opConfig->usesLocations;

        $initialTab = in_array($request->query('tab'), ['tab', 'table', 'order'], true)
            ? (string) $request->query('tab')
            : ($usesTabs ? 'tab' : ($usesTables ? 'table' : 'order'));

        return Inertia::render('Attendances/Search', [
            'openAttendances' => $formattedAttendances,
            'recentClosedAttendances' => $recentClosedAttendances,
            'tabs' => $tabs,
            'serviceLocations' => $serviceLocations,
            'channels' => $channels,
            'tableCredits' => $tableCredits,
            'orders' => $orderCards,
            'usesTabs' => $usesTabs,
            'usesTables' => $usesTables,
            'locationLabel' => $opConfig->locationLabel,
            'locationLabelPlural' => $opConfig->locationLabelPlural,
            'isCustomLocationLabel' => $opConfig->isCustomLocationLabel,
            'initialTab' => $initialTab,
            'initialQuery' => is_string($request->query('q')) ? trim($request->query('q')) : '',
        ]);
    }

    public function deliverOrder(Order $order): RedirectResponse
    {
        $order->loadMissing(['attendance', 'items']);

        abort_unless($order->attendance?->venue_id === app('tenant')->id, 404);

        $finalStatus = PreparationStatus::query()
            ->where('is_final', true)
            ->orderBy('sort_order')
            ->first();

        $now = now();

        DB::connection(OperationalConnection::current())->transaction(function () use ($order, $finalStatus, $now): void {
            foreach ($order->items as $item) {
                if ($item->ready_at === null) {
                    $update = ['ready_at' => $now];
                    if ($finalStatus !== null) {
                        $update['preparation_status_id'] = $finalStatus->id;
                    }
                    $item->update($update);
                }
            }

            $order->update([
                'status' => OrderStatus::Delivered,
                'delivered_at' => $now,
            ]);
        });

        event(new OrderStatusUpdated($order->fresh()));

        return back();
    }

    public function nudgeOrder(Order $order): RedirectResponse
    {
        $order->loadMissing('attendance');

        abort_unless($order->attendance?->venue_id === app('tenant')->id, 404);

        $order->update([
            'nudged_at' => now(),
        ]);

        event(new OrderStatusUpdated($order->fresh()));

        return back();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildOrderStationCards(Attendance $attendance, Order $order): array
    {
        if ($order->items->isEmpty()) {
            return [];
        }

        /** @var Collection<string, Collection<int, OrderItem>> $grouped */
        $grouped = $order->items->groupBy(
            fn (OrderItem $item): string => (string) ($item->product?->kitchen_station_id ?? 'general')
        );

        $cards = [];

        foreach ($grouped as $stationKey => $stationItems) {
            $firstItem = $stationItems->first();
            $stationName = $firstItem?->product?->kitchenStation?->name;

            $allReady = $stationItems->every(
                fn (OrderItem $item): bool => $item->ready_at !== null || (bool) $item->preparationStatus?->is_final
            );
            $anyPreparing = $stationItems->contains(
                fn (OrderItem $item): bool => $item->preparationStatus !== null && ! $item->preparationStatus->is_initial
            );

            if ($order->status === OrderStatus::Delivered || $order->delivered_at !== null) {
                $stage = 'delivered';
            } elseif ($allReady || $order->status === OrderStatus::Ready) {
                $stage = 'ready';
            } elseif ($anyPreparing || $order->status === OrderStatus::InPreparation) {
                $stage = 'in_preparation';
            } else {
                $stage = 'received';
            }

            $latestReadyAt = $stationItems
                ->pluck('ready_at')
                ->filter()
                ->sortDesc()
                ->first();

            $cards[] = [
                'key' => $order->id.':'.$stationKey,
                'order_id' => $order->id,
                'order_number' => (int) $order->order_number,
                'station_name' => $stationName,
                'attendance_id' => $attendance->id,
                'service_location_id' => $attendance->service_location_id,
                'service_location_name' => $attendance->serviceLocation?->name,
                'tab_code' => $attendance->tabLabel(),
                'waiter_name' => $order->createdBy?->name ?? $attendance->claimedBy?->name ?? $attendance->createdBy?->name,
                'status_stage' => $stage,
                'created_at' => $order->created_at?->toIso8601String(),
                'ready_at' => ($latestReadyAt ?? ($stage === 'ready' ? $order->updated_at : null))?->toIso8601String(),
                'delivered_at' => ($order->delivered_at ?? ($stage === 'delivered' ? $order->updated_at : null))?->toIso8601String(),
                'nudged_at' => $order->nudged_at?->toIso8601String(),
                'items' => $stationItems->map(fn (OrderItem $item): array => [
                    'id' => $item->id,
                    'name' => $item->combo?->name ?? $item->product?->name ?? 'Item',
                    'quantity' => (int) $item->quantity,
                ])->values()->all(),
            ];
        }

        return $cards;
    }
}
