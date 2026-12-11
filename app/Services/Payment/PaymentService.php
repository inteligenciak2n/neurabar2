<?php

namespace App\Services\Payment;

use App\Models\Orders\Attendance;
use App\Models\Settings\CoverChargeOption;
use App\Models\Settings\VenueSettings;

class PaymentService
{
    /**
     * Calculate payment totals for an attendance.
     *
     * @param  list<array{id?: string, quantity?: int}>  $coverQuantities
     * @param  iterable<int, Attendance>  $attendances
     * @return array{items_total: float, cover_charge_total: float, service_fee_total: float, delivery_fee_total: float, grand_total: float}
     */
    public function calculateTotal(
        Attendance $attendance,
        ?int $partySize = null,
        float $deliveryFee = 0.0,
        array $coverQuantities = [],
        bool $applyCover = true,
        bool $applyServiceFee = true,
        iterable $attendances = [],
        ?float $coverChargeOverride = null,
        float $discountAmount = 0.0,
    ): array {
        $sources = collect($attendances);
        if ($sources->isEmpty()) {
            $sources = collect([$attendance]);
        }

        $itemsTotal = $sources
            ->unique(fn (Attendance $source): string => (string) $source->id)
            ->sum(fn (Attendance $source): float => $this->itemsTotal($source));

        $settings = VenueSettings::withoutGlobalScopes()
            ->where('venue_id', $attendance->venue_id)
            ->firstOrFail();

        $partySize = max($partySize ?? (int) $attendance->party_size, 0);
        $coverChargeTotal = $applyCover
            ? ($coverChargeOverride !== null
                ? round(max($coverChargeOverride, 0), 2)
                : $this->coverChargeTotal($attendance->venue_id, $settings, $partySize, $coverQuantities))
            : 0.0;

        $subtotal = $itemsTotal + $coverChargeTotal;
        $serviceFeePct = (float) $settings->service_fee_percent;
        $serviceFeeTotal = $applyServiceFee
            ? round($subtotal * ($serviceFeePct / 100), 2)
            : 0.0;
        $deliveryFeeTotal = round($deliveryFee, 2);
        $grossBeforeDiscount = round($subtotal + $serviceFeeTotal + $deliveryFeeTotal, 2);
        $appliedDiscount = round(min(max($discountAmount, 0), $grossBeforeDiscount), 2);
        $grandTotal = round(max($grossBeforeDiscount - $appliedDiscount, 0), 2);

        return [
            'items_total' => round($itemsTotal, 2),
            'cover_charge_total' => round($coverChargeTotal, 2),
            'service_fee_total' => $serviceFeeTotal,
            'delivery_fee_total' => $deliveryFeeTotal,
            'discount_amount' => $appliedDiscount,
            'grand_total' => $grandTotal,
        ];
    }

    public function itemsTotal(Attendance $attendance): float
    {
        $attendance->loadMissing('orders.items.modifiers');

        $itemsTotal = 0.0;

        foreach ($attendance->orders as $order) {
            foreach ($order->items as $item) {
                $modifiersTotal = $item->modifiers->sum(fn ($m) => (float) $m->extra_price_snapshot);
                $itemsTotal += ((float) $item->unit_price + $modifiersTotal) * $item->quantity;
            }
        }

        return round($itemsTotal, 2);
    }

    /**
     * @param  iterable<int, Attendance>  $attendances
     * @return array{count: int, quantity: int}
     */
    public function pendingItemsSummary(iterable $attendances): array
    {
        $count = 0;
        $quantity = 0;

        foreach ($attendances as $attendance) {
            $attendance->loadMissing('orders.items.preparationStatus');

            foreach ($attendance->orders as $order) {
                foreach ($order->items as $item) {
                    if ($item->ready_at || $item->preparationStatus?->is_final) {
                        continue;
                    }

                    $count++;
                    $quantity += (int) $item->quantity;
                }
            }
        }

        return [
            'count' => $count,
            'quantity' => $quantity,
        ];
    }

    /**
     * @param  list<array{id?: string, quantity?: int}>  $coverQuantities
     */
    private function coverChargeTotal(string $venueId, VenueSettings $settings, int $partySize, array $coverQuantities): float
    {
        $baseCover = (float) $settings->cover_charge;
        $baseTotal = $partySize > 0 ? $baseCover * $partySize : 0.0;

        $quantitiesById = [];

        foreach ($coverQuantities as $row) {
            $optionId = (string) ($row['id'] ?? '');
            $quantity = (int) ($row['quantity'] ?? 0);

            if ($optionId === '' || $quantity <= 0) {
                continue;
            }

            $quantitiesById[$optionId] = ($quantitiesById[$optionId] ?? 0) + $quantity;
        }

        if ($quantitiesById === []) {
            return $baseTotal;
        }

        $options = CoverChargeOption::query()
            ->where('venue_id', $venueId)
            ->whereIn('id', array_keys($quantitiesById))
            ->get();

        $optionsTotal = 0.0;

        foreach ($options as $option) {
            $amount = (float) $option->amount;

            if ($amount <= 0) {
                continue;
            }

            $optionsTotal += $amount * $quantitiesById[(string) $option->id];
        }

        return $baseTotal + $optionsTotal;
    }

    public function splitTotal(float $total, int $partySize): float
    {
        if ($partySize <= 0) {
            return $total;
        }

        return round($total / $partySize, 2);
    }
}
