<?php

namespace App\Http\Controllers\Orders;

use App\Actions\Orders\LinkAttendanceTabAction;
use App\Actions\Orders\OpenAttendanceAction;
use App\Actions\Orders\TakeAttendantOrderAction;
use App\Enums\ServiceRequestType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Menu\MenuPreviewController;
use App\Http\Requests\Orders\LinkAttendanceTabRequest;
use App\Http\Requests\Orders\StoreAttendanceRequest;
use App\Http\Requests\Orders\StoreAttendantOrderRequest;
use App\Http\Requests\Orders\UpdateAttendanceRequest;
use App\Models\Orders\Attendance;
use App\Models\Orders\AttendanceAuditLog;
use App\Models\Orders\ServiceRequest;
use App\Models\Settings\AttendanceChannel;
use App\Models\Settings\ServiceLocation;
use App\Models\Settings\Tab;
use App\Services\Payment\TableCreditService;
use App\Support\VenueOperationConfig;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function index(): Response
    {
        return $this->renderBoard();
    }

    public function create(): Response
    {
        $mode = request()->query('mode', 'order');

        return app(MenuPreviewController::class)->live(is_string($mode) ? $mode : 'order');
    }

    public function takeOrder(StoreAttendantOrderRequest $request, TakeAttendantOrderAction $action): RedirectResponse
    {
        $orders = $action->executeBatch(app('tenant'), $request);

        return back()->with('placed_order_number', $orders->last()->order_number);
    }

    public function store(StoreAttendanceRequest $request, OpenAttendanceAction $action)
    {
        $venue = app('tenant');

        $attendance = $action->execute($venue, $request);

        if ($request->boolean('stay')) {
            return back();
        }

        return redirect()->route('orders.take', $attendance);
    }

    public function show(Attendance $attendance): Response
    {
        $venue = app('tenant');

        $attendance->load([
            'orders' => fn ($q) => $q->latest(),
            'orders.items.product.category:id,name,color,sort_order',
            'orders.items.combo:id,name',
            'orders.items.preparationStatus:id,name,color,is_final',
            'attendanceChannel:id,name,requires_tab',
            'tab:id,code',
            'serviceLocation',
            'createdBy',
            'deliveryAddress',
        ]);

        $tableAttendances = collect();

        if ($attendance->service_location_id) {
            $tableAttendances = Attendance::open()
                ->where('service_location_id', $attendance->service_location_id)
                ->with([
                    'tab:id,code',
                    'createdBy',
                    'orders' => fn ($q) => $q->latest(),
                    'orders.items.product.category:id,name,color,sort_order',
                    'orders.items.combo:id,name',
                    'orders.items.preparationStatus:id,name,color,is_final',
                ])
                ->get()
                ->sortBy(fn (Attendance $item): string => (string) ($item->tab?->code ?? $item->code ?? ''), SORT_NATURAL)
                ->values();
        }

        $tabsEnabled = VenueOperationConfig::forVenue($venue->id)->tabsEnabled;

        if (! $tabsEnabled && $attendance->attendanceChannel !== null) {
            $attendance->attendanceChannel->setAttribute('requires_tab', false);
        }

        $occupiedTabIds = Attendance::open()->whereNotNull('tab_id')->pluck('tab_id');

        $availableTabs = $tabsEnabled
            ? Tab::query()
                ->where('venue_id', $venue->id)
                ->where('active', true)
                ->whereNotIn('id', $occupiedTabIds)
                ->orderByRaw('length(code), code')
                ->get(['id', 'code'])
            : collect();

        return Inertia::render('Attendances/Show', [
            'attendance' => $attendance,
            'venueId' => $venue->id,
            'tableAttendances' => $tableAttendances,
            'availableTabs' => $availableTabs,
        ]);
    }

    public function orders(Attendance $attendance): JsonResponse
    {
        $attendance->load(['orders' => fn ($q) => $q->latest(), 'orders.items.product', 'orders.items.preparationStatus']);

        return response()->json($attendance->orders);
    }

    public function update(UpdateAttendanceRequest $request, Attendance $attendance)
    {
        $attendance->loadMissing(['serviceLocation:id,name', 'tab:id,code']);
        $previousLocationId = $attendance->service_location_id;
        $previousLocationName = $attendance->serviceLocation?->name;

        try {
            $attendance->update($request->validated());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'This tab card is already in use.']);
        }

        if (
            array_key_exists('service_location_id', $request->validated())
            && (string) $previousLocationId !== (string) $attendance->service_location_id
        ) {
            $attendance->load('serviceLocation:id,name');
            $tabCode = $attendance->tabLabel();
            AttendanceAuditLog::create([
                'venue_id' => $attendance->venue_id,
                'attendance_id' => $attendance->id,
                'event_type' => AttendanceAuditLog::TYPE_TAB_TABLE_CHANGED,
                'summary' => $tabCode !== null ? "Comanda {$tabCode} trocou de mesa" : 'Atendimento trocou de mesa',
                'from_label' => $previousLocationName ?? 'Sem mesa',
                'to_label' => $attendance->serviceLocation?->name ?? 'Sem mesa',
                'performed_by' => $request->user()?->id,
                'performed_by_name' => $request->user()?->name,
            ]);
        }

        if ($request->boolean('stay')) {
            return back();
        }

        return redirect()->route('attendances.show', $attendance->id);
    }

    public function linkTab(LinkAttendanceTabRequest $request, Attendance $attendance, LinkAttendanceTabAction $action): RedirectResponse
    {
        $originalId = $attendance->id;
        $linked = $action->execute($attendance, $request->validated('tab_id'));
        $previous = (string) url()->previous();

        if ($linked->id !== $originalId && str_contains($previous, $originalId)) {
            return redirect()->route('attendances.show', $linked->id)
                ->with('success', 'Tab linked.');
        }

        return back()->with('success', 'Tab linked.');
    }

    private function renderBoard(bool $startWithForm = false): Response
    {
        $venue = app('tenant');

        $attendances = Attendance::open()
            ->with([
                'attendanceChannel:id,name,requires_tab',
                'tab:id,code',
                'serviceLocation',
                'createdBy',
                'deliveryAddress',
                'payment.paymentItems',
                'orders' => fn ($q) => $q->latest(),
                'orders.items.product:id,name',
                'orders.items.combo:id,name',
                'orders.items.preparationStatus:id,is_final',
            ])
            ->latest()
            ->get();

        $tableCreditService = app(TableCreditService::class);
        $tableCredits = [];

        $attendances->each(function (Attendance $attendance) use ($tableCreditService, &$tableCredits): void {
            $attendance->setAttribute('paid_amount', $attendance->payment?->paidAmount() ?? 0.0);

            if ($attendance->service_location_id !== null && ! array_key_exists((string) $attendance->service_location_id, $tableCredits)) {
                $balance = $tableCreditService->availableBalance($attendance);
                if ($balance > 0.009) {
                    $tableCredits[(string) $attendance->service_location_id] = $balance;
                }
            }
        });

        $serviceLocations = ServiceLocation::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'default_attendance_channel_id']);

        $occupiedTabIds = Attendance::open()->whereNotNull('tab_id')->pluck('tab_id');

        $channels = AttendanceChannel::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'requires_tab', 'requires_customer_identifier', 'uses_service_location', 'color']);

        $allAvailableTabs = Tab::query()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->whereNotIn('id', $occupiedTabIds)
            ->orderByRaw('length(code), code')
            ->get(['id', 'code', 'tab_series_id']);

        // Chamados de "chamar garçom p/ anotar pedido" e "fechar conta" — as
        // mensagens de texto do Direct Garçom têm painel próprio (/direct-waiter).
        $serviceCallRequests = ServiceRequest::open()
            ->where('type', '!=', ServiceRequestType::Message)
            ->latest()
            ->limit(50)
            ->get(['id', 'service_location_id', 'attendance_id', 'type', 'status', 'created_at']);

        $opConfig = VenueOperationConfig::forVenue(
            venueId: $venue->id,
            channels: $channels,
            serviceLocations: $serviceLocations,
            openAttendances: $attendances,
        );

        if (! $opConfig->tabsEnabled) {
            $channels->each(fn (AttendanceChannel $ch) => $ch->setAttribute('requires_tab', false));
            $attendances->each(function (Attendance $attendance): void {
                if ($attendance->attendanceChannel !== null) {
                    $attendance->attendanceChannel->setAttribute('requires_tab', false);
                }
            });
        }

        $tabs = $opConfig->tabsEnabled ? $allAvailableTabs : collect();

        return Inertia::render('Attendances/Index', [
            'attendances' => $attendances,
            'tableCredits' => $tableCredits,
            'serviceLocations' => $serviceLocations,
            'channels' => $channels,
            'tabs' => $tabs,
            'tabSeries' => $opConfig->tabsEnabled
                ? $venue->tabSeries()->orderBy('prefix')->get(['id', 'prefix', 'notes'])
                : collect(),
            'venueId' => $venue->id,
            'serviceCallRequests' => $serviceCallRequests,
            'startWithForm' => $startWithForm,
            'usesTabs' => $opConfig->usesTabs,
            'usesTables' => $opConfig->usesLocations,
            'locationLabel' => $opConfig->locationLabel,
            'locationLabelPlural' => $opConfig->locationLabelPlural,
            'isCustomLocationLabel' => $opConfig->isCustomLocationLabel,
        ]);
    }
}
