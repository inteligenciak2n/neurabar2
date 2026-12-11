<?php

namespace App\Http\Controllers\Orders;

use App\Actions\Orders\CorrectAttendanceAction;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orders\StoreAttendanceCorrectionRequest;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Support\VenueOperationConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceCorrectionController extends Controller
{
    public function index(Request $request): Response
    {
        $venue = app('tenant');

        $openAttendances = Attendance::open()
            ->with([
                'tab:id,code',
                'serviceLocation:id,name',
                'attendanceChannel:id,name',
                'orders' => fn ($q) => $q->orderBy('created_at'),
                'orders.items' => fn ($q) => $q->orderBy('created_at'),
                'orders.items.product:id,name',
                'orders.items.combo:id,name',
                'orders.items.modifiers:id,order_item_id,extra_price_snapshot',
                'orders.items.preparationStatus:id,name,is_initial,is_final',
            ])
            ->orderBy('created_at')
            ->get();

        $formattedAttendances = $openAttendances->map(function (Attendance $attendance): array {
            $items = [];

            foreach ($attendance->orders as $order) {
                foreach ($order->items as $item) {
                    $modifiersTotal = $item->modifiers->sum(
                        fn ($modifier): float => (float) $modifier->extra_price_snapshot
                    );
                    $lineTotal = round(((float) $item->unit_price + $modifiersTotal) * (int) $item->quantity, 2);

                    $items[] = [
                        'id' => $item->id,
                        'order_id' => $order->id,
                        'order_number' => (int) $order->order_number,
                        'attendance_id' => $attendance->id,
                        'tab_code' => $attendance->tabLabel(),
                        'service_location_id' => $attendance->service_location_id,
                        'service_location_name' => $attendance->serviceLocation?->name,
                        'name' => $item->combo?->name ?? $item->product?->name ?? 'Item',
                        'quantity' => (int) $item->quantity,
                        'total_price' => $lineTotal,
                        'status_stage' => $this->resolveItemStage($order, $item),
                        'created_at' => ($item->created_at ?? $order->created_at)?->toIso8601String(),
                    ];
                }
            }

            return [
                'id' => $attendance->id,
                'tab_id' => $attendance->tab_id,
                'tab_code' => $attendance->tabLabel(),
                'service_location_id' => $attendance->service_location_id,
                'service_location_name' => $attendance->serviceLocation?->name,
                'channel_name' => $attendance->attendanceChannel?->name,
                'customer_identifier' => $attendance->customer_identifier,
                'items' => $items,
            ];
        })->values();

        $allActiveTabs = Tab::query()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->orderByRaw('length(code), code')
            ->get(['id', 'code']);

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

        $opConfig = VenueOperationConfig::forVenue(
            venueId: $venue->id,
            channels: $channels,
            serviceLocations: $serviceLocations,
            tabs: $allActiveTabs,
            openAttendances: $openAttendances,
        );

        $tabs = $opConfig->tabsEnabled ? $allActiveTabs : collect();
        $usesTabs = $opConfig->usesTabs;
        $usesTables = $opConfig->usesLocations;

        $initialBy = in_array($request->query('by'), ['table', 'tab', 'order'], true)
            ? (string) $request->query('by')
            : ($usesTables ? 'table' : ($usesTabs ? 'tab' : 'order'));

        return Inertia::render('Attendances/Correct', [
            'openAttendances' => $formattedAttendances,
            'tabs' => $tabs,
            'serviceLocations' => $serviceLocations,
            'usesTabs' => $usesTabs,
            'usesTables' => $usesTables,
            'locationLabel' => $opConfig->locationLabel,
            'locationLabelPlural' => $opConfig->locationLabelPlural,
            'isCustomLocationLabel' => $opConfig->isCustomLocationLabel,
            'initialBy' => $initialBy,
            'initialQuery' => is_string($request->query('q')) ? trim($request->query('q')) : '',
        ]);
    }

    public function store(StoreAttendanceCorrectionRequest $request, CorrectAttendanceAction $action): RedirectResponse
    {
        $action->execute($request->validated(), $request->user()?->id);

        return redirect()->route('attendances.index')
            ->with('success', 'Attendance updated successfully.');
    }

    private function resolveItemStage(Order $order, OrderItem $item): string
    {
        if ($order->status === OrderStatus::Delivered || $order->delivered_at !== null) {
            return 'delivered';
        }

        if ($item->ready_at !== null || (bool) $item->preparationStatus?->is_final || $order->status === OrderStatus::Ready) {
            return 'ready';
        }

        if (($item->preparationStatus !== null && ! $item->preparationStatus->is_initial) || $order->status === OrderStatus::InPreparation) {
            return 'in_preparation';
        }

        return 'pending';
    }
}
