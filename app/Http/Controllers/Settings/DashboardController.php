<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AttendanceStatus;
use App\Enums\ModuleCode;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Menu\Product;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Orders\ServiceRequest;
use App\Models\Payment\Payment;
use App\Models\Settings\KitchenStation;
use App\Models\Settings\ServiceLocation;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Support\VenueOperationConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController
{
    public function index(Request $request): Response
    {
        /** @var Venue $venue */
        $venue = app('tenant');
        $venueId = $venue->id;
        $timezone = $venue->timezone ?: config('app.timezone', 'America/Sao_Paulo');
        $nowTz = Carbon::now($timezone);
        $todayStartUtc = $nowTz->copy()->startOfDay()->setTimezone(config('app.timezone', 'UTC'));
        $todayEndUtc = $nowTz->copy()->endOfDay()->setTimezone(config('app.timezone', 'UTC'));

        $openAttendancesCount = Attendance::open()->count();

        $itemsInPreparation = OrderItem::inPreparation()
            ->whereHas(
                'order.attendance',
                fn ($q) => $q->where('venue_id', $venueId)->where('status', AttendanceStatus::Open)
            )
            ->count();

        $todaysRevenue = (float) Payment::today()
            ->whereHas(
                'attendance',
                fn ($q) => $q->where('venue_id', $venueId)->where('status', AttendanceStatus::Closed)
            )
            ->sum('grand_total');

        $attendancesList = Attendance::open()
            ->with([
                'serviceLocation:id,name',
                'tab:id,code',
                'payment.paymentItems',
                'orders' => fn ($q) => $q->orderBy('created_at'),
                'orders.items.product:id,name,kitchen_station_id',
                'orders.items.product.kitchenStation:id,name',
                'orders.items.combo:id,name',
                'orders.items.modifiers:id,order_item_id,extra_price_snapshot',
                'orders.items.preparationStatus:id,name,is_initial,is_final',
            ])
            ->latest()
            ->get();

        $pendingByStation = OrderItem::inPreparation()
            ->whereHas(
                'order.attendance',
                fn ($q) => $q->where('venue_id', $venueId)->where('status', AttendanceStatus::Open)
            )
            ->whereHas('product')
            ->select(DB::raw('count(*) as pending_count'), 'products.kitchen_station_id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->groupBy('products.kitchen_station_id')
            ->pluck('pending_count', 'kitchen_station_id');

        $assignableStations = KitchenStation::active()
            ->assignableToProducts()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $stationsSummary = $assignableStations->map(fn (KitchenStation $station) => array_merge(
            $station->toArray(),
            ['pending_items_count' => (int) ($pendingByStation[$station->id] ?? 0)]
        ));

        $controlPanel = $this->buildControlPanel(
            $venue,
            $request->user(),
            $attendancesList,
            $assignableStations,
            $nowTz,
            $todayStartUtc,
            $todayEndUtc,
            $timezone,
        );

        return Inertia::render('Dashboard', [
            'open_attendances_count' => $openAttendancesCount,
            'items_in_preparation' => $itemsInPreparation,
            'todays_revenue' => $todaysRevenue,
            'attendances_list' => $attendancesList->take(20)->values(),
            'stations_summary' => $stationsSummary,
            'control_panel' => $controlPanel,
        ]);
    }

    /**
     * @param  Collection<int, Attendance>  $openAttendances
     * @param  Collection<int, KitchenStation>  $assignableStations
     * @return array<string, mixed>
     */
    private function buildControlPanel(
        Venue $venue,
        ?User $currentUser,
        Collection $openAttendances,
        Collection $assignableStations,
        Carbon $nowTz,
        Carbon $todayStartUtc,
        Carbon $todayEndUtc,
        string $timezone,
    ): array {
        $venueId = $venue->id;

        $allLocations = ServiceLocation::withoutGlobalScopes()
            ->where('venue_id', $venueId)
            ->where('active', true)
            ->orderByRaw('length(name), name')
            ->get(['id', 'name', 'default_attendance_channel_id']);

        $opConfig = VenueOperationConfig::forVenue(
            venueId: $venueId,
            serviceLocations: $allLocations,
            openAttendances: $openAttendances,
        );
        $fallbackLocationName = $opConfig->locationLabel ?? 'Local';

        // 1. Money KPIs (sold today = received today + receivable on open tables)
        $closedTodayAttendances = Attendance::query()
            ->where('status', AttendanceStatus::Closed)
            ->whereBetween('closed_at', [$todayStartUtc, $todayEndUtc])
            ->with([
                'payment.paymentItems',
                'orders.items.modifiers:id,order_item_id,extra_price_snapshot',
            ])
            ->get();

        $receivedToday = 0.0;
        $closedAttendancesCount = $closedTodayAttendances->count();

        foreach ($closedTodayAttendances as $att) {
            if ($att->payment !== null) {
                $receivedToday += $this->netReceivedForPayment($att->payment);
            }
        }

        $receivableToday = 0.0;
        $openTableIds = [];
        $openAttendancesCreatedTodayCount = 0;

        foreach ($openAttendances as $att) {
            if ($att->created_at !== null && $att->created_at->between($todayStartUtc, $todayEndUtc)) {
                $openAttendancesCreatedTodayCount++;
            }

            if ($att->service_location_id !== null) {
                $openTableIds[(string) $att->service_location_id] = true;
            }

            $consumption = $this->attendanceItemsTotal($att);
            $partialReceived = $att->payment !== null ? $this->netReceivedForPayment($att->payment) : 0.0;
            $receivedToday += $partialReceived;
            $receivableToday += max($consumption - $partialReceived, 0.0);
        }

        $receivedToday = round($receivedToday, 2);
        $receivableToday = round($receivableToday, 2);
        $soldToday = round($receivedToday + $receivableToday, 2);
        $attendancesTodayCount = max($closedAttendancesCount + $openAttendancesCreatedTodayCount, $openAttendances->count());
        $averageTicket = $attendancesTodayCount > 0 ? round($soldToday / $attendancesTodayCount, 2) : 0.0;

        // 2. Live operations ("O que está acontecendo agora") + Alerts ("Precisa de atenção")
        $stationQueues = [];
        foreach ($assignableStations as $station) {
            $stationQueues[(string) $station->id] = [
                'id' => (string) $station->id,
                'name' => $station->name,
                'pending_orders' => [], // order_id => ['order_id', 'order_number', 'created_at', 'table_name', 'location_id']
            ];
        }

        $readyUndelivered = []; // list of ['order_id', 'order_number', 'ready_minutes', 'location_id', 'table_name']
        $attentionLocationIds = [];
        $alerts = [];

        foreach ($openAttendances as $att) {
            $tableName = $att->serviceLocation?->name;
            $locationId = $att->service_location_id !== null ? (string) $att->service_location_id : null;
            $latestOrderAt = null;

            foreach ($att->orders as $order) {
                if ($order->created_at !== null && ($latestOrderAt === null || $order->created_at->gt($latestOrderAt))) {
                    $latestOrderAt = $order->created_at;
                }

                if ($order->items->isEmpty()) {
                    continue;
                }

                if ($order->status === OrderStatus::Delivered || $order->delivered_at !== null) {
                    continue;
                }

                $allItemsReady = $order->items->every(
                    fn (OrderItem $item): bool => $item->ready_at !== null || (bool) $item->preparationStatus?->is_final
                );

                if ($allItemsReady || $order->status === OrderStatus::Ready) {
                    $readyAt = $order->items->pluck('ready_at')->filter()->sortDesc()->first() ?? $order->updated_at ?? $order->created_at;
                    $readyMinutes = $readyAt !== null ? max(0, (int) $readyAt->diffInMinutes(now())) : 0;

                    $readyUndelivered[] = [
                        'order_id' => $order->id,
                        'order_number' => (int) $order->order_number,
                        'ready_minutes' => $readyMinutes,
                        'location_id' => $locationId,
                        'table_name' => $tableName,
                    ];

                    if ($readyMinutes >= 5 && $locationId !== null) {
                        $attentionLocationIds[$locationId] = true;
                    }

                    continue;
                }

                // Pending order items grouped by station
                foreach ($order->items as $item) {
                    if ($item->ready_at !== null || (bool) $item->preparationStatus?->is_final) {
                        continue;
                    }

                    $stationId = (string) ($item->product?->kitchen_station_id ?? '');
                    if ($stationId !== '' && isset($stationQueues[$stationId])) {
                        $stationQueues[$stationId]['pending_orders'][$order->id] = [
                            'order_id' => $order->id,
                            'order_number' => (int) $order->order_number,
                            'created_at' => $order->created_at,
                            'table_name' => $tableName,
                            'location_id' => $locationId,
                        ];
                    }
                }
            }

            // Long-open idle table alert (>= 120 min open and >= 45 min since last order)
            if ($locationId !== null && $att->created_at !== null) {
                $openMinutes = (int) $att->created_at->diffInMinutes(now());
                $idleMinutes = $latestOrderAt !== null ? (int) $latestOrderAt->diffInMinutes(now()) : $openMinutes;

                if ($openMinutes >= 120 && $idleMinutes >= 45) {
                    $attentionLocationIds[$locationId] = true;
                    $alerts[] = [
                        'key' => 'idle-table-'.$locationId,
                        'severity' => 'warning',
                        'type' => 'idle_table',
                        'table_name' => $tableName ?? $fallbackLocationName,
                        'table_query' => $this->extractTableQuery($tableName),
                        'open_minutes' => $openMinutes,
                        'idle_minutes' => $idleMinutes,
                        'priority' => 30,
                    ];
                }
            }
        }

        // Build station queue cards & overdue kitchen/bar alerts
        $stationCards = [];
        foreach ($stationQueues as $queue) {
            $ordersList = array_values($queue['pending_orders']);
            $oldestMinutes = null;

            foreach ($ordersList as $entry) {
                $waitMin = $entry['created_at'] !== null ? max(0, (int) $entry['created_at']->diffInMinutes(now())) : 0;
                if ($oldestMinutes === null || $waitMin > $oldestMinutes) {
                    $oldestMinutes = $waitMin;
                }

                if ($waitMin >= 15) {
                    if ($entry['location_id'] !== null) {
                        $attentionLocationIds[$entry['location_id']] = true;
                    }
                    $alerts[] = [
                        'key' => 'overdue-order-'.$entry['order_id'].'-'.$queue['id'],
                        'severity' => $waitMin >= 25 ? 'danger' : 'warning',
                        'type' => 'overdue_order',
                        'station_name' => $queue['name'],
                        'order_id' => $entry['order_id'],
                        'order_number' => $entry['order_number'],
                        'minutes' => $waitMin,
                        'priority' => $waitMin >= 25 ? 12 : 20,
                    ];
                }
            }

            $stationCards[] = [
                'id' => $queue['id'],
                'name' => $queue['name'],
                'count' => count($ordersList),
                'oldest_minutes' => $oldestMinutes,
                'severity' => $oldestMinutes !== null && $oldestMinutes >= 25
                    ? 'danger'
                    : ($oldestMinutes !== null && $oldestMinutes >= 15 ? 'warning' : 'normal'),
            ];
        }

        // Ready-undelivered summary & alerts
        usort($readyUndelivered, static fn (array $a, array $b): int => $b['ready_minutes'] <=> $a['ready_minutes']);
        $oldestReady = $readyUndelivered[0] ?? null;

        foreach ($readyUndelivered as $entry) {
            if ($entry['ready_minutes'] >= 5) {
                $alerts[] = [
                    'key' => 'ready-undelivered-'.$entry['order_id'],
                    'severity' => 'danger',
                    'type' => 'ready_undelivered',
                    'order_id' => $entry['order_id'],
                    'order_number' => $entry['order_number'],
                    'minutes' => $entry['ready_minutes'],
                    'priority' => 5,
                ];
            }
        }

        // Waiter calls ("Chamados de garçom")
        $openServiceRequests = ServiceRequest::open()
            ->with('serviceLocation:id,name')
            ->orderBy('created_at')
            ->get();

        $oldestCall = $openServiceRequests->first();
        $oldestCallMinutes = $oldestCall?->created_at !== null
            ? max(0, (int) $oldestCall->created_at->diffInMinutes(now()))
            : null;

        foreach ($openServiceRequests as $req) {
            if ($req->service_location_id !== null) {
                $attentionLocationIds[(string) $req->service_location_id] = true;
            }
            $reqMin = $req->created_at !== null ? max(0, (int) $req->created_at->diffInMinutes(now())) : 0;
            $alerts[] = [
                'key' => 'waiter-call-'.$req->id,
                'severity' => $reqMin >= 5 ? 'danger' : 'warning',
                'type' => 'waiter_call',
                'table_name' => $req->serviceLocation?->name ?? $fallbackLocationName,
                'table_query' => $this->extractTableQuery($req->serviceLocation?->name),
                'minutes' => $reqMin,
                'priority' => $reqMin >= 5 ? 8 : 18,
            ];
        }

        // 3. System health strip ("Internet", "Cardápio digital", etc.)
        $hasActiveMenuProducts = Product::query()
            ->where('active', true)
            ->whereHas('category.menu', fn ($q) => $q->where('venue_id', $venueId)->where('active', true))
            ->exists();

        $systemChecks = [
            [
                'key' => 'digital_menu',
                'ok' => $hasActiveMenuProducts,
                'reason' => $hasActiveMenuProducts ? null : 'no_active_items',
            ],
        ];

        if (! $hasActiveMenuProducts) {
            $alerts[] = [
                'key' => 'digital-menu-empty',
                'severity' => 'danger',
                'type' => 'digital_menu_empty',
                'priority' => 15,
            ];
        }

        $hasDirectPrint = in_array(ModuleCode::DirectPrint->value, $venue->activeModules(), true);

        // Deduplicate & prioritize alerts
        $uniqueAlerts = [];
        foreach ($alerts as $alert) {
            $uniqueAlerts[$alert['key']] = $alert;
        }
        $sortedAlerts = array_values($uniqueAlerts);
        usort($sortedAlerts, static fn (array $a, array $b): int => ($a['priority'] <=> $b['priority']));

        // 4. Tables / Locations map ("Mesas" / "Quartos" / "Cabanas" / "Locais")
        $distinctPrefixes = $allLocations
            ->map(static fn (ServiceLocation $loc): string => mb_strtolower(trim((string) preg_replace('/\d+.*$/u', '', $loc->name))))
            ->filter()
            ->unique()
            ->count();

        $tablesMap = $allLocations->map(function (ServiceLocation $loc) use ($openTableIds, $attentionLocationIds, $distinctPrefixes): array {
            $id = (string) $loc->id;
            $status = isset($attentionLocationIds[$id])
                ? 'attention'
                : (isset($openTableIds[$id]) ? 'occupied' : 'free');

            return [
                'id' => $id,
                'name' => $loc->name,
                'short_label' => $distinctPrefixes > 1 ? $loc->name : $this->extractTableQuery($loc->name),
                'status' => $status,
            ];
        })->values()->all();

        $occupiedTablesCount = count(array_filter(
            $tablesMap,
            static fn (array $t): bool => $t['status'] !== 'free'
        ));

        // 5. Team in system ("Equipe no sistema") & Prep stations ("Setores de preparo")
        $team = $this->buildTeamList($venue, $currentUser, $openAttendances, $timezone);
        $prepStations = $this->buildPrepStationsList($stationCards);

        // 6. Sales by hour ("Vendas por hora")
        $salesByHour = $this->buildHourlySales($closedTodayAttendances, $openAttendances, $nowTz, $timezone);

        return [
            'venue_name' => $venue->name,
            'current_time' => $nowTz->format('H:i'),
            'current_hour' => (int) $nowTz->format('G'),
            'uses_locations' => $opConfig->usesLocations,
            'uses_tabs' => $opConfig->usesTabs,
            'location_label' => $opConfig->locationLabel,
            'location_label_plural' => $opConfig->locationLabelPlural,
            'is_custom_location_label' => $opConfig->isCustomLocationLabel,
            'money' => [
                'sold_today' => $soldToday,
                'attendances_count' => $attendancesTodayCount,
                'average_ticket' => $averageTicket,
                'received_today' => $receivedToday,
                'receivable_today' => $receivableToday,
                'open_tables_count' => max($occupiedTablesCount, $openAttendances->count() > 0 && $occupiedTablesCount === 0 ? $openAttendances->count() : 0),
            ],
            'now' => [
                'stations' => $stationCards,
                'ready_undelivered' => [
                    'count' => count($readyUndelivered),
                    'oldest_order_number' => $oldestReady['order_number'] ?? null,
                    'oldest_minutes' => $oldestReady['ready_minutes'] ?? null,
                    'severity' => $oldestReady !== null
                        ? ($oldestReady['ready_minutes'] >= 5 ? 'danger' : 'warning')
                        : 'normal',
                ],
                'waiter_calls' => [
                    'count' => $openServiceRequests->count(),
                    'oldest_table_name' => $oldestCall?->serviceLocation?->name,
                    'oldest_minutes' => $oldestCallMinutes,
                    'severity' => $openServiceRequests->isNotEmpty()
                        ? (($oldestCallMinutes ?? 0) >= 5 ? 'danger' : 'warning')
                        : 'normal',
                ],
            ],
            'tables' => [
                'occupied_count' => $occupiedTablesCount,
                'total_count' => count($tablesMap),
                'items' => $tablesMap,
            ],
            'team' => $team,
            'prep_stations' => $prepStations,
            'alerts' => array_slice($sortedAlerts, 0, 8),
            'sales_by_hour' => $salesByHour,
            'system_checks' => $systemChecks,
            'has_direct_print' => $hasDirectPrint,
        ];
    }

    /**
     * @param  Collection<int, Attendance>  $openAttendances
     * @return array{online_count: int, members: list<array<string, mixed>>}
     */
    private function buildTeamList(
        Venue $venue,
        ?User $currentUser,
        Collection $openAttendances,
        string $timezone,
    ): array {
        $users = $venue->users()
            ->where('users.active', true)
            ->get(['users.id', 'users.name']);

        $userIds = $users->pluck('id')->all();
        $sessionActivityByUser = [];

        if ($userIds !== []) {
            try {
                $rows = DB::connection('saas')
                    ->table('sessions')
                    ->whereIn('user_id', $userIds)
                    ->select('user_id', DB::raw('max(last_activity) as last_seen'))
                    ->groupBy('user_id')
                    ->get();

                foreach ($rows as $row) {
                    $sessionActivityByUser[(string) $row->user_id] = (int) $row->last_seen;
                }
            } catch (\Throwable) {
                // Ignore if sessions table is unavailable (e.g. array driver without table)
            }
        }

        // Count distinct open tables per staff member (claimed_by or created_by)
        $tablesByUser = [];
        foreach ($openAttendances as $att) {
            $actorId = (string) ($att->claimed_by_user_id ?? $att->created_by ?? '');
            if ($actorId === '') {
                continue;
            }
            $tableKey = (string) ($att->service_location_id ?? $att->id);
            $tablesByUser[$actorId][$tableKey] = true;
        }

        $onlineThreshold = now()->subMinutes(15)->timestamp;
        $members = [];

        foreach ($users as $user) {
            $uid = (string) $user->id;
            $lastSeenTs = $sessionActivityByUser[$uid] ?? null;
            $isCurrent = $currentUser !== null && (string) $currentUser->id === $uid;
            $isOnline = $isCurrent || ($lastSeenTs !== null && $lastSeenTs >= $onlineThreshold);

            $roleRaw = $user->pivot?->role;
            $roleValue = $roleRaw instanceof UserRole ? $roleRaw->value : (string) ($roleRaw ?? 'attendant');

            $handledTables = isset($tablesByUser[$uid]) ? count($tablesByUser[$uid]) : 0;
            $leftAt = ! $isOnline && $lastSeenTs !== null
                ? Carbon::createFromTimestamp($lastSeenTs, $timezone)->format('H:i')
                : null;

            $members[] = [
                'id' => $uid,
                'name' => $user->name,
                'initials' => $this->initials($user->name),
                'role' => $roleValue,
                'online' => $isOnline,
                'handled_tables' => $handledTables,
                'left_at' => $leftAt,
            ];
        }

        usort($members, static function (array $a, array $b): int {
            if ($a['online'] !== $b['online']) {
                return $a['online'] ? -1 : 1;
            }

            return strcmp($a['name'], $b['name']);
        });

        $onlineCount = count(array_filter($members, static fn (array $m): bool => $m['online']));

        return [
            'online_count' => $onlineCount,
            'members' => array_slice($members, 0, 10),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $stationCards
     * @return array{active_count: int, stations: list<array<string, mixed>>}
     */
    private function buildPrepStationsList(array $stationCards): array
    {
        $stations = array_map(fn (array $station): array => [
            'id' => $station['id'],
            'name' => $station['name'],
            'initials' => $this->initials($station['name']),
            'pending_orders' => (int) $station['count'],
            'oldest_minutes' => $station['oldest_minutes'],
            'severity' => $station['severity'],
        ], $stationCards);

        return [
            'active_count' => count($stations),
            'stations' => $stations,
        ];
    }

    /**
     * @param  Collection<int, Attendance>  $closedToday
     * @param  Collection<int, Attendance>  $openAttendances
     * @return list<array{hour: int, label: string, total: float, is_current: bool}>
     */
    private function buildHourlySales(
        Collection $closedToday,
        Collection $openAttendances,
        Carbon $nowTz,
        string $timezone,
    ): array {
        $totalsByHour = [];
        $todayDate = $nowTz->toDateString();

        $all = $closedToday->concat($openAttendances);

        foreach ($all as $att) {
            foreach ($att->orders as $order) {
                $orderTs = $order->created_at?->copy()->setTimezone($timezone);
                if ($orderTs === null || $orderTs->toDateString() !== $todayDate) {
                    continue;
                }

                $hour = (int) $orderTs->format('G');
                $orderTotal = 0.0;
                foreach ($order->items as $item) {
                    $modifiersTotal = $item->modifiers->sum(fn ($m): float => (float) $m->extra_price_snapshot);
                    $orderTotal += ((float) $item->unit_price + $modifiersTotal) * (int) $item->quantity;
                }
                $totalsByHour[$hour] = round(($totalsByHour[$hour] ?? 0.0) + $orderTotal, 2);
            }
        }

        $currentHour = (int) $nowTz->format('G');
        $earliestActiveHour = $totalsByHour !== [] ? min(array_keys($totalsByHour)) : max(0, $currentHour - 10);
        $startHour = min($earliestActiveHour, max(0, $currentHour - 10));

        $bars = [];
        for ($h = $startHour; $h <= $currentHour; $h++) {
            $bars[] = [
                'hour' => $h,
                'label' => sprintf('%02dh', $h),
                'total' => round($totalsByHour[$h] ?? 0.0, 2),
                'is_current' => $h === $currentHour,
            ];
        }

        return $bars;
    }

    private function attendanceItemsTotal(Attendance $attendance): float
    {
        $total = 0.0;
        foreach ($attendance->orders as $order) {
            foreach ($order->items as $item) {
                $modifiersTotal = $item->modifiers->sum(fn ($m): float => (float) $m->extra_price_snapshot);
                $total += ((float) $item->unit_price + $modifiersTotal) * (int) $item->quantity;
            }
        }

        return round($total, 2);
    }

    private function netReceivedForPayment(Payment $payment): float
    {
        $nonCreditPaid = $payment->paymentItems
            ->reject(fn ($item): bool => $item->method === PaymentMethod::TableCredit)
            ->sum(fn ($item): float => (float) $item->amount);

        if ($nonCreditPaid <= 0.009 && $payment->paymentItems->isEmpty()) {
            return round((float) $payment->grand_total, 2);
        }

        return round(max($nonCreditPaid - (float) $payment->change_amount, 0.0), 2);
    }

    private function extractTableQuery(?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return '';
        }

        if (preg_match('/\d+/', $name, $matches) === 1) {
            return $matches[0];
        }

        return trim($name);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        if (count($parts) >= 2) {
            return mb_strtoupper(mb_substr($parts[0], 0, 1).mb_substr($parts[1], 0, 1));
        }

        return mb_strtoupper(mb_substr(trim($name), 0, 2));
    }
}
