<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AttendanceStatus;
use App\Enums\ModuleCode;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Orders\Attendance;
use App\Models\Orders\AttendanceAuditLog;
use App\Models\Payment\Payment;
use App\Models\Tenant\Venue;
use App\Models\User;
use App\Support\VenueOperationConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class DailySummaryController extends Controller
{
    private const FREE_HISTORY_DAYS = 2;

    public function index(Request $request): Response
    {
        /** @var Venue $venue */
        $venue = app('tenant');
        $timezone = $venue->timezone ?: config('app.timezone', 'America/Sao_Paulo');
        $today = Carbon::now($timezone)->startOfDay();

        $rawDate = $request->query('date');
        try {
            $selectedDate = is_string($rawDate) && trim($rawDate) !== ''
                ? Carbon::createFromFormat('Y-m-d', trim($rawDate), $timezone)->startOfDay()
                : $today->copy();
        } catch (\Throwable) {
            $selectedDate = $today->copy();
        }

        if ($selectedDate->gt($today)) {
            $selectedDate = $today->copy();
        }

        $daysAgo = (int) $selectedDate->diffInDays($today);
        $hasFullHistoryAccess = in_array(ModuleCode::FinancialDashboard->value, $venue->activeModules(), true);
        $isLocked = ! $hasFullHistoryAccess && $daysAgo > self::FREE_HISTORY_DAYS;

        $userRole = $request->user()?->currentVenueRole();
        $canManageSubscription = in_array($userRole, [UserRole::Owner, UserRole::GeneralManager], true);

        $summary = $isLocked
            ? null
            : $this->buildSummary($venue, $selectedDate, $timezone);

        $opConfig = VenueOperationConfig::forVenue($venue->id);

        return Inertia::render('Dashboard/DailySummary', [
            'venueName' => $venue->name,
            'selectedDate' => $selectedDate->toDateString(),
            'today' => $today->toDateString(),
            'minFreeDate' => $today->copy()->subDays(self::FREE_HISTORY_DAYS)->toDateString(),
            'freeHistoryDays' => self::FREE_HISTORY_DAYS,
            'daysAgo' => $daysAgo,
            'hasFullHistoryAccess' => $hasFullHistoryAccess,
            'isLocked' => $isLocked,
            'canManageSubscription' => $canManageSubscription,
            'usesTabs' => $opConfig->usesTabs,
            'usesLocations' => $opConfig->usesLocations,
            'locationLabel' => $opConfig->locationLabel,
            'locationLabelPlural' => $opConfig->locationLabelPlural,
            'isCustomLocationLabel' => $opConfig->isCustomLocationLabel,
            'summary' => $summary,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSummary(Venue $venue, Carbon $selectedDate, string $timezone): array
    {
        $dayStartUtc = $selectedDate->copy()->startOfDay()->setTimezone(config('app.timezone', 'UTC'));
        $dayEndUtc = $selectedDate->copy()->endOfDay()->setTimezone(config('app.timezone', 'UTC'));

        /** @var Collection<int, Attendance> $attendances */
        $attendances = Attendance::query()
            ->where(function ($query) use ($dayStartUtc, $dayEndUtc): void {
                $query->where(function ($closed) use ($dayStartUtc, $dayEndUtc): void {
                    $closed->where('status', AttendanceStatus::Closed)
                        ->whereBetween('closed_at', [$dayStartUtc, $dayEndUtc]);
                })->orWhere(function ($open) use ($dayStartUtc, $dayEndUtc): void {
                    $open->where('status', AttendanceStatus::Open)
                        ->whereBetween('created_at', [$dayStartUtc, $dayEndUtc]);
                });
            })
            ->with([
                'serviceLocation:id,name',
                'tab:id,code',
                'payment.paymentItems',
                'orders.items.product.category:id,name',
                'orders.items.combo:id,name',
                'orders.items.modifiers:id,order_item_id,extra_price_snapshot',
            ])
            ->get();

        // Collect actor names from saas DB cleanly (avoids cross-connection relation queries)
        $paymentCreatorIds = $attendances
            ->map(fn (Attendance $a): ?string => $a->payment?->created_by)
            ->filter()
            ->unique()
            ->values();

        $userNames = $paymentCreatorIds->isNotEmpty()
            ? User::query()->whereIn('id', $paymentCreatorIds)->pluck('name', 'id')
            : collect();

        $itemsTotal = 0.0;
        $coverChargeTotal = 0.0;
        $coverPeople = 0;
        $serviceFeeTotal = 0.0;
        $deliveryFeeTotal = 0.0;
        $discountsTotal = 0.0;
        $discountsRows = [];

        $receivedTotal = 0.0;
        $paymentsCount = 0;
        $paymentMethods = []; // method => ['method' => string, 'count' => int, 'total' => float]

        $openTotal = 0.0;
        $openBreakdownMap = []; // key => ['label' => string, 'amount' => float]

        $categorySales = []; // category => ['name' => string, 'quantity' => int, 'total' => float]
        $itemSales = []; // key => ['name' => string, 'category_name' => string, 'quantity' => int, 'total' => float]
        $itemsSoldQuantity = 0;

        $timestamps = [];

        foreach ($attendances as $attendance) {
            if ($attendance->created_at !== null) {
                $timestamps[] = $attendance->created_at->copy()->setTimezone($timezone);
            }
            if ($attendance->closed_at !== null) {
                $timestamps[] = $attendance->closed_at->copy()->setTimezone($timezone);
            }

            $attendanceItemsTotal = 0.0;

            foreach ($attendance->orders as $order) {
                foreach ($order->items as $item) {
                    $qty = (int) $item->quantity;
                    $modifiersTotal = $item->modifiers->sum(fn ($m): float => (float) $m->extra_price_snapshot);
                    $lineTotal = round(((float) $item->unit_price + $modifiersTotal) * $qty, 2);

                    $attendanceItemsTotal += $lineTotal;
                    $itemsSoldQuantity += $qty;

                    $categoryName = $item->product?->category?->name ?? ($item->combo !== null ? 'Combos' : 'Outros');
                    $itemName = $item->combo?->name ?? $item->product?->name ?? 'Item';

                    if (! isset($categorySales[$categoryName])) {
                        $categorySales[$categoryName] = [
                            'name' => $categoryName,
                            'quantity' => 0,
                            'total' => 0.0,
                        ];
                    }
                    $categorySales[$categoryName]['quantity'] += $qty;
                    $categorySales[$categoryName]['total'] = round($categorySales[$categoryName]['total'] + $lineTotal, 2);

                    $itemKey = $itemName.'|'.$categoryName;
                    if (! isset($itemSales[$itemKey])) {
                        $itemSales[$itemKey] = [
                            'name' => $itemName,
                            'category_name' => $categoryName,
                            'quantity' => 0,
                            'total' => 0.0,
                        ];
                    }
                    $itemSales[$itemKey]['quantity'] += $qty;
                    $itemSales[$itemKey]['total'] = round($itemSales[$itemKey]['total'] + $lineTotal, 2);
                }
            }

            $attendanceItemsTotal = round($attendanceItemsTotal, 2);
            /** @var ?Payment $payment */
            $payment = $attendance->payment;

            if ($payment !== null && $attendance->status === AttendanceStatus::Closed) {
                $itemsTotal = round($itemsTotal + (float) $payment->items_total, 2);
                $coverChargeTotal = round($coverChargeTotal + (float) $payment->cover_charge_total, 2);
                if ((float) $payment->cover_charge_total > 0) {
                    $coverPeople += max((int) $payment->party_size, 0);
                }
                $serviceFeeTotal = round($serviceFeeTotal + (float) $payment->service_fee_total, 2);
                $deliveryFeeTotal = round($deliveryFeeTotal + (float) $payment->delivery_fee_total, 2);

                $discountAmount = round((float) $payment->discount_amount, 2);
                if ($discountAmount > 0.009) {
                    $discountsTotal = round($discountsTotal + $discountAmount, 2);
                    $discountsRows[] = [
                        'id' => $payment->id,
                        'time' => ($payment->created_at ?? $attendance->closed_at)?->copy()->setTimezone($timezone)->format('H:i') ?? '--:--',
                        'location_label' => $this->formatLocationLabel($attendance),
                        'reason' => $payment->discount_reason ?: '—',
                        'actor_name' => $payment->created_by !== null ? (string) ($userNames[$payment->created_by] ?? '—') : '—',
                        'amount' => $discountAmount,
                    ];
                }

                $netReceivedForPayment = $this->accumulatePaymentItems($payment, $paymentMethods, $paymentsCount);
                $receivedTotal = round($receivedTotal + $netReceivedForPayment, 2);
            } else {
                // Open attendance (possibly with partial payment)
                $itemsTotal = round($itemsTotal + $attendanceItemsTotal, 2);
                $partialReceived = 0.0;

                if ($payment !== null) {
                    $partialReceived = $this->accumulatePaymentItems($payment, $paymentMethods, $paymentsCount);
                    $receivedTotal = round($receivedTotal + $partialReceived, 2);
                }

                $remainingOpen = round(max($attendanceItemsTotal - $partialReceived, 0), 2);
                if ($remainingOpen > 0.009) {
                    $openTotal = round($openTotal + $remainingOpen, 2);
                    $openKey = (string) ($attendance->service_location_id ?? $attendance->id);
                    $openLabel = $attendance->serviceLocation?->name
                        ?? ($attendance->tabLabel() !== null ? 'Comanda '.$attendance->tabLabel() : ($attendance->customer_identifier ?: 'Atendimento'));

                    if (! isset($openBreakdownMap[$openKey])) {
                        $openBreakdownMap[$openKey] = [
                            'label' => $openLabel,
                            'amount' => 0.0,
                        ];
                    }
                    $openBreakdownMap[$openKey]['amount'] = round($openBreakdownMap[$openKey]['amount'] + $remainingOpen, 2);
                }
            }
        }

        $soldNet = round($itemsTotal + $coverChargeTotal + $serviceFeeTotal + $deliveryFeeTotal - $discountsTotal, 2);
        $verifiedTotal = round($receivedTotal + $openTotal, 2);
        $difference = round($verifiedTotal - $soldNet, 2);
        $matched = abs($difference) <= 0.01;

        $attendancesCount = $attendances->count();
        $averageTicket = $attendancesCount > 0 ? round($soldNet / $attendancesCount, 2) : 0.0;

        // Sort categories and compute share %
        $categoriesTotalValue = array_sum(array_column($categorySales, 'total'));
        $salesByCategory = collect($categorySales)
            ->sortByDesc('total')
            ->values()
            ->map(function (array $row) use ($categoriesTotalValue): array {
                $row['share_percent'] = $categoriesTotalValue > 0
                    ? round(($row['total'] / $categoriesTotalValue) * 100, 1)
                    : 0.0;

                return $row;
            })
            ->all();

        $sortedItemsSold = collect($itemSales)
            ->sortByDesc('total')
            ->values()
            ->all();

        $sortedPaymentMethods = collect($paymentMethods)
            ->sortByDesc('total')
            ->values()
            ->all();

        // Audit logs for cancelled items & swaps/changes
        $auditLogs = AttendanceAuditLog::query()
            ->whereBetween('created_at', [$dayStartUtc, $dayEndUtc])
            ->orderBy('created_at')
            ->get();

        $cancelledRows = [];
        $cancelledItemsCount = 0;
        $cancelledTotalValue = 0.0;
        $changeRows = [];

        foreach ($auditLogs as $log) {
            $time = $log->created_at?->copy()->setTimezone($timezone)->format('H:i') ?? '--:--';

            if ($log->event_type === AttendanceAuditLog::TYPE_ITEM_CANCELLED) {
                $qty = max((int) $log->quantity, 1);
                $amt = round((float) $log->amount, 2);
                $cancelledItemsCount += $qty;
                $cancelledTotalValue = round($cancelledTotalValue + $amt, 2);
                $cancelledRows[] = [
                    'id' => $log->id,
                    'time' => $time,
                    'location_label' => $log->location_label ?: '—',
                    'item_label' => $log->summary,
                    'reason' => $log->reason ?: '—',
                    'actor_name' => $log->performed_by_name ?: '—',
                    'amount' => $amt,
                ];
            } else {
                $changeRows[] = [
                    'id' => $log->id,
                    'time' => $time,
                    'summary' => $log->summary,
                    'from_label' => $log->from_label ?: '—',
                    'to_label' => $log->to_label ?: '—',
                    'actor_name' => $log->performed_by_name ?: '—',
                ];
            }
        }

        usort($timestamps, static fn (Carbon $a, Carbon $b): int => $a->timestamp <=> $b->timestamp);
        $firstTime = $timestamps !== [] ? $timestamps[0]->format('H:i') : null;
        $lastTime = $timestamps !== [] ? $timestamps[count($timestamps) - 1]->format('H:i') : null;

        return [
            'first_activity_time' => $firstTime,
            'last_activity_time' => $lastTime,
            'kpis' => [
                'sold_net' => $soldNet,
                'received_total' => $receivedTotal,
                'payments_count' => $paymentsCount,
                'open_total' => $openTotal,
                'open_tables_count' => count($openBreakdownMap),
                'attendances_count' => $attendancesCount,
                'average_ticket' => $averageTicket,
                'items_sold_quantity' => $itemsSoldQuantity,
                'cancelled_items_count' => $cancelledItemsCount,
            ],
            'reconciliation' => [
                'matched' => $matched,
                'difference' => $difference,
                'sold' => [
                    'items_total' => $itemsTotal,
                    'cover_charge_total' => $coverChargeTotal,
                    'cover_people' => $coverPeople,
                    'service_fee_total' => $serviceFeeTotal,
                    'delivery_fee_total' => $deliveryFeeTotal,
                    'discounts_count' => count($discountsRows),
                    'discounts_total' => $discountsTotal,
                    'total' => $soldNet,
                ],
                'verified' => [
                    'received_total' => $receivedTotal,
                    'open_breakdown' => array_values($openBreakdownMap),
                    'total' => $verifiedTotal,
                ],
            ],
            'sales_by_category' => [
                'total_quantity' => $itemsSoldQuantity,
                'total_value' => round($categoriesTotalValue, 2),
                'rows' => $salesByCategory,
            ],
            'payment_methods' => [
                'total_count' => $paymentsCount,
                'total_received' => $receivedTotal,
                'rows' => $sortedPaymentMethods,
            ],
            'items_sold' => $sortedItemsSold,
            'cancelled_orders' => [
                'total_items' => $cancelledItemsCount,
                'total_value' => $cancelledTotalValue,
                'rows' => $cancelledRows,
            ],
            'discounts' => [
                'total_count' => count($discountsRows),
                'total_value' => $discountsTotal,
                'rows' => $discountsRows,
            ],
            'audit_changes' => [
                'total_count' => count($changeRows),
                'rows' => $changeRows,
            ],
        ];
    }

    /**
     * @param  array<string, array{method: string, count: int, total: float}>  $paymentMethods
     */
    private function accumulatePaymentItems(Payment $payment, array &$paymentMethods, int &$paymentsCount): float
    {
        $changeRemaining = round((float) $payment->change_amount, 2);
        $netForPayment = 0.0;

        foreach ($payment->paymentItems as $item) {
            if ($item->method === PaymentMethod::TableCredit) {
                continue;
            }

            $methodKey = $item->method->value;
            $amount = round((float) $item->amount, 2);

            if ($changeRemaining > 0 && $item->method === PaymentMethod::Cash) {
                $deduct = min($amount, $changeRemaining);
                $amount = round($amount - $deduct, 2);
                $changeRemaining = round($changeRemaining - $deduct, 2);
            }

            if (! isset($paymentMethods[$methodKey])) {
                $paymentMethods[$methodKey] = [
                    'method' => $methodKey,
                    'count' => 0,
                    'total' => 0.0,
                ];
            }

            $paymentMethods[$methodKey]['count']++;
            $paymentMethods[$methodKey]['total'] = round($paymentMethods[$methodKey]['total'] + $amount, 2);
            $paymentsCount++;
            $netForPayment = round($netForPayment + $amount, 2);
        }

        // If change was left on a non-cash overpayment, subtract from total net received cleanly
        if ($changeRemaining > 0.009) {
            $netForPayment = round(max($netForPayment - $changeRemaining, 0), 2);
        }

        return $netForPayment;
    }

    private function formatLocationLabel(Attendance $attendance): string
    {
        $parts = array_filter([
            $attendance->serviceLocation?->name,
            $attendance->tabLabel() !== null ? 'Cmd '.$attendance->tabLabel() : null,
        ]);

        if ($parts !== []) {
            return implode(' · ', $parts);
        }

        return $attendance->customer_identifier ?: '—';
    }
}
