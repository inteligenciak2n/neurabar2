<?php

namespace App\Actions\Orders;

use App\Enums\AttendanceStatus;
use App\Enums\OrderStatus;
use App\Events\Orders\OrderPlaced;
use App\Http\Requests\Orders\StoreOrderRequest;
use App\Models\Menu\Combo;
use App\Models\Menu\ModifierOption;
use App\Models\Menu\ProductVariation;
use App\Models\Orders\Attendance;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Support\OperationalConnection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlaceOrderAction
{
    public function execute(Attendance $attendance, StoreOrderRequest $request): Order
    {
        $validated = $request->validated();

        return $this->createOrder(
            attendance: $attendance,
            items: $validated['items'] ?? [],
            combos: $validated['combos'] ?? [],
            createdBy: $request->user()?->id,
        );
    }

    /**
     * @param  array<int, array{items?: array<int, array<string, mixed>>, combos?: array<int, array<string, mixed>>}>  $entries
     * @return array{
     *     variations: Collection<string, ProductVariation>,
     *     modifierOptions: Collection<string, ModifierOption>,
     *     combos: Collection<string, Combo>,
     *     initialStatusId: string|null
     * }
     */
    public function buildCatalogCache(array $entries): array
    {
        $variationIds = [];
        $modifierOptionIds = [];
        $comboIds = [];

        foreach ($entries as $entry) {
            foreach ($entry['items'] ?? [] as $itemData) {
                if (! empty($itemData['variation_id'])) {
                    $variationIds[] = $itemData['variation_id'];
                }

                foreach ($itemData['modifiers'] ?? [] as $modifierData) {
                    if (! empty($modifierData['modifier_option_id'])) {
                        $modifierOptionIds[] = $modifierData['modifier_option_id'];
                    }
                }
            }

            foreach ($entry['combos'] ?? [] as $comboData) {
                if (! empty($comboData['combo_id'])) {
                    $comboIds[] = $comboData['combo_id'];
                }
            }
        }

        $variationIds = array_values(array_unique($variationIds));
        $modifierOptionIds = array_values(array_unique($modifierOptionIds));
        $comboIds = array_values(array_unique($comboIds));

        return [
            'variations' => $variationIds !== []
                ? ProductVariation::whereIn('id', $variationIds)->get()->keyBy('id')
                : collect(),
            'modifierOptions' => $modifierOptionIds !== []
                ? ModifierOption::whereIn('id', $modifierOptionIds)->get()->keyBy('id')
                : collect(),
            'combos' => $comboIds !== []
                ? Combo::with('items.product', 'items.variation')->whereIn('id', $comboIds)->get()->keyBy('id')
                : collect(),
            'initialStatusId' => app('tenant')->initialStatus?->id,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $combos
     * @param  array{
     *     variations: Collection<string, ProductVariation>,
     *     modifierOptions: Collection<string, ModifierOption>,
     *     combos: Collection<string, Combo>,
     *     initialStatusId: string|null
     * }|null  $catalogCache
     */
    public function createOrder(
        Attendance $attendance,
        array $items,
        array $combos,
        ?string $createdBy,
        bool $dispatchEvent = true,
        ?array $catalogCache = null,
        bool $withinTransaction = false,
    ): Order {
        if ($attendance->status !== AttendanceStatus::Open) {
            throw ValidationException::withMessages([
                'attendance' => 'Cannot place order on a closed attendance.',
            ]);
        }

        $cache = $catalogCache ?? $this->buildCatalogCache([
            ['items' => $items, 'combos' => $combos],
        ]);

        $persist = function () use ($attendance, $items, $combos, $createdBy, $cache): Order {
            $orderNumber = Order::where('attendance_id', $attendance->id)->max('order_number') + 1;

            $order = Order::create([
                'attendance_id' => $attendance->id,
                'order_number' => $orderNumber,
                'status' => OrderStatus::Open,
                'created_by' => $createdBy,
            ]);

            foreach ($items as $itemData) {
                $unitPrice = $itemData['unit_price'];

                if (! empty($itemData['variation_id'])) {
                    $variation = $cache['variations']->get($itemData['variation_id'])
                        ?? ProductVariation::findOrFail($itemData['variation_id']);
                    $unitPrice = $variation->price;
                }

                $item = OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $itemData['product_id'],
                    'variation_id' => $itemData['variation_id'] ?? null,
                    'quantity' => $itemData['quantity'],
                    'unit_price' => $unitPrice,
                    'notes' => $itemData['notes'] ?? null,
                    'preparation_status_id' => $cache['initialStatusId'],
                ]);

                foreach ($itemData['modifiers'] ?? [] as $modifierData) {
                    $modifierOption = $cache['modifierOptions']->get($modifierData['modifier_option_id'])
                        ?? ModifierOption::findOrFail($modifierData['modifier_option_id']);

                    $item->modifiers()->create([
                        'modifier_option_id' => $modifierData['modifier_option_id'],
                        'extra_price_snapshot' => $modifierOption->extra_price,
                    ]);
                }
            }

            foreach ($combos as $comboData) {
                $combo = $cache['combos']->get($comboData['combo_id'])
                    ?? Combo::with('items.product', 'items.variation')->findOrFail($comboData['combo_id']);

                foreach ($combo->items as $comboItem) {
                    $unitPrice = $comboItem->variation
                        ? $comboItem->variation->price
                        : $comboItem->product->price;

                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $comboItem->product_id,
                        'variation_id' => $comboItem->variation_id ?? null,
                        'combo_id' => $combo->id,
                        'quantity' => $comboItem->quantity ?? 1,
                        'unit_price' => $unitPrice,
                        'notes' => null,
                        'preparation_status_id' => $cache['initialStatusId'],
                    ]);
                }
            }

            return $order;
        };

        $order = $withinTransaction
            ? $persist()
            : DB::connection(OperationalConnection::current())->transaction($persist);

        if ($dispatchEvent) {
            event(new OrderPlaced($order->load('attendance')));
        }

        return $order;
    }
}
