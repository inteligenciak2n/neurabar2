<?php

namespace App\Http\Requests\Orders;

use App\Models\Menu\Category;
use App\Models\Menu\Combo;
use App\Models\Menu\Menu;
use App\Models\Menu\ModifierGroup;
use App\Models\Menu\ModifierOption;
use App\Models\Menu\Product;
use App\Models\Menu\ProductVariation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreOrderRequest extends FormRequest
{
    /** @var Collection<string, mixed>|null */
    protected ?Collection $activeProducts = null;

    /** @var Collection<string, mixed>|null */
    protected ?Collection $variationPriceMap = null;

    /** @var Collection<string, string>|null */
    protected ?Collection $tenantModifierOptionIds = null;

    /** @var Collection<string, mixed>|null */
    protected ?Collection $activeComboIds = null;

    /** @var Collection<string, Collection<int, string>>|null */
    protected ?Collection $productRequiredModifierGroupIds = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function resolveMenuData(): void
    {
        if ($this->activeProducts !== null) {
            return;
        }

        $venue = app('tenant');

        $menuIds = Menu::withoutGlobalScopes()->where('venue_id', $venue->id)->pluck('id');
        $categoryIds = Category::withoutGlobalScopes()->whereIn('menu_id', $menuIds)->pluck('id');

        $this->activeProducts = Product::withoutGlobalScopes()
            ->whereIn('category_id', $categoryIds)
            ->where('active', true)
            ->get(['id', 'price']);

        $this->variationPriceMap = ProductVariation::whereIn('product_id', $this->activeProducts->pluck('id'))
            ->where('active', true)
            ->get(['id', 'product_id', 'price'])
            ->keyBy('id');

        $venueModifierGroupIds = ModifierGroup::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->pluck('id');

        $this->tenantModifierOptionIds = ModifierOption::whereIn('modifier_group_id', $venueModifierGroupIds)
            ->where('active', true)
            ->pluck('id');

        $this->activeComboIds = Combo::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->where('active', true)
            ->pluck('id');

        // Map product_id -> [required modifier_group_ids] via pivot
        $operationalConnection = app()->bound('operational_connection')
            ? app('operational_connection')
            : 'operation_default_1';

        $this->productRequiredModifierGroupIds = DB::connection($operationalConnection)->table('product_modifier_group')
            ->join('modifier_groups', 'modifier_groups.id', '=', 'product_modifier_group.modifier_group_id')
            ->where('modifier_groups.venue_id', $venue->id)
            ->where('modifier_groups.required', true)
            ->whereIn('product_modifier_group.product_id', $this->activeProducts->pluck('id'))
            ->select('product_modifier_group.product_id', 'modifier_groups.id as group_id')
            ->get()
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->pluck('group_id'));
    }

    public function prepareForValidation(): void
    {
        $items = $this->input('items', []);

        if (! is_array($items)) {
            return;
        }

        $this->merge(['items' => $this->fillItemPrices($items)]);
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, mixed>
     */
    protected function fillItemPrices(array $items): array
    {
        $this->resolveMenuData();

        $priceMap = $this->activeProducts->pluck('price', 'id');
        $variationSimpleMap = $this->variationPriceMap->pluck('price', 'id');

        return array_map(function (mixed $item) use ($priceMap, $variationSimpleMap): mixed {
            if (! is_array($item)) {
                return $item;
            }

            if (! isset($item['unit_price']) || $item['unit_price'] === null) {
                $variationId = $item['variation_id'] ?? null;
                $productId = $item['product_id'] ?? null;

                if ($variationId && $variationSimpleMap->has($variationId)) {
                    $item['unit_price'] = (float) $variationSimpleMap->get($variationId);
                } elseif ($productId && $priceMap->has($productId)) {
                    $item['unit_price'] = (float) $priceMap->get($productId);
                }
            }

            return $item;
        }, $items);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->itemRules();
    }

    /** @return array<string, mixed> */
    protected function itemRules(string $prefix = ''): array
    {
        $this->resolveMenuData();

        $activeProductIds = $this->activeProducts->pluck('id');
        $priceMap = $this->activeProducts->pluck('price', 'id');
        $variationPriceMap = $this->variationPriceMap;
        $tenantModifierOptionIds = $this->tenantModifierOptionIds;

        return [
            "{$prefix}items" => ['present', 'array'],
            "{$prefix}items.*.product_id" => ['required', 'uuid', Rule::in($activeProductIds)],
            "{$prefix}items.*.variation_id" => ['nullable', 'uuid', Rule::in($variationPriceMap->keys()->all())],
            "{$prefix}items.*.quantity" => ['required', 'integer', 'min:1'],
            "{$prefix}items.*.unit_price" => [
                'required',
                'numeric',
                'min:0',
                function (string $attribute, mixed $value, \Closure $fail) use ($priceMap, $variationPriceMap): void {
                    if ($value === null) {
                        return;
                    }

                    $itemPath = preg_replace('/\.unit_price$/', '', $attribute) ?? $attribute;
                    $productId = $this->input("{$itemPath}.product_id");
                    $variationId = $this->input("{$itemPath}.variation_id");

                    if ($variationId && $variationPriceMap->has($variationId)) {
                        $expectedPrice = (float) $variationPriceMap->get($variationId)->price;
                        if (abs((float) $value - $expectedPrice) > 0.001) {
                            $fail('The unit price does not match the variation price.');
                        }
                    } elseif ($productId && $priceMap->has($productId)) {
                        $expectedPrice = (float) $priceMap->get($productId);
                        if (abs((float) $value - $expectedPrice) > 0.001) {
                            $fail('The unit price does not match the current product price.');
                        }
                    }
                },
            ],
            "{$prefix}items.*.notes" => ['nullable', 'string', 'max:500'],
            "{$prefix}items.*.modifiers" => ['nullable', 'array'],
            "{$prefix}items.*.modifiers.*.modifier_option_id" => ['required', 'uuid', Rule::in($tenantModifierOptionIds)],
            "{$prefix}combos" => ['nullable', 'array'],
            "{$prefix}combos.*.combo_id" => ['required', 'uuid', Rule::in($this->activeComboIds)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->resolveMenuData();

        $validator->after(function (Validator $v): void {
            $this->validateOrderEntries($v, [
                [
                    'prefix' => '',
                    'items' => $this->input('items', []),
                    'combos' => $this->input('combos', []),
                ],
            ]);
        });
    }

    /**
     * @param  array<int, array{prefix: string, items: mixed, combos: mixed}>  $entries
     */
    protected function validateOrderEntries(Validator $v, array $entries): void
    {
        $allProvidedOptionIds = collect($entries)
            ->flatMap(fn (array $entry) => is_array($entry['items']) ? $entry['items'] : [])
            ->flatMap(fn (mixed $item) => is_array($item) ? ($item['modifiers'] ?? []) : [])
            ->pluck('modifier_option_id')
            ->filter()
            ->unique()
            ->values();

        $optionToGroupMap = $allProvidedOptionIds->isNotEmpty()
            ? ModifierOption::whereIn('id', $allProvidedOptionIds)->pluck('modifier_group_id', 'id')
            : collect();

        $missingGroupNames = [];

        foreach ($entries as $entry) {
            $prefix = $entry['prefix'];
            $items = is_array($entry['items']) ? $entry['items'] : [];
            $combos = is_array($entry['combos']) ? $entry['combos'] : [];

            if (empty($items) && empty($combos)) {
                $v->errors()->add("{$prefix}items", 'At least one item or combo is required.');
            }

            foreach ($items as $index => $itemData) {
                if (! is_array($itemData)) {
                    continue;
                }

                $productId = $itemData['product_id'] ?? null;

                if (! $productId || ! $this->productRequiredModifierGroupIds?->has($productId)) {
                    continue;
                }

                $requiredGroupIds = $this->productRequiredModifierGroupIds->get($productId);
                $providedGroupIds = collect($itemData['modifiers'] ?? [])
                    ->pluck('modifier_option_id')
                    ->map(fn (mixed $optionId) => $optionToGroupMap->get($optionId))
                    ->filter();

                foreach ($requiredGroupIds as $groupId) {
                    if (! $providedGroupIds->contains($groupId)) {
                        if (! array_key_exists($groupId, $missingGroupNames)) {
                            $missingGroupNames[$groupId] = ModifierGroup::find($groupId)?->name ?? $groupId;
                        }

                        $v->errors()->add(
                            "{$prefix}items.{$index}.modifiers",
                            'A selection from the required modifier group "'.$missingGroupNames[$groupId].'" is missing.'
                        );
                    }
                }
            }
        }
    }
}
