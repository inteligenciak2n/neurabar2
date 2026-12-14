<?php

namespace App\Http\Requests\Menu;

use App\Models\Menu\Menu;
use App\Models\Menu\Product;
use App\Models\Settings\KitchenStation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->exists('removable_ingredients')) {
            return;
        }

        $this->merge([
            'removable_ingredients' => Product::normalizeRemovableIngredients($this->input('removable_ingredients')),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $venue = app('tenant');

        $menuIds = Menu::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->pluck('id')
            ->all();

        $stationIds = KitchenStation::withoutGlobalScopes()
            ->where('venue_id', $venue->id)
            ->assignableToProducts()
            ->pluck('id')
            ->all();

        $operationalConnection = app()->bound('operational_connection') ? app('operational_connection') : 'operation_default_1';

        return [
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0'],
            'category_id' => ['required', 'uuid', Rule::exists("{$operationalConnection}.menu_categories", 'id')->whereIn('menu_id', $menuIds)],
            'kitchen_station_id' => ['nullable', 'uuid', Rule::in($stationIds)],
            'description' => ['nullable', 'string', 'max:1000'],
            'removable_ingredients' => ['sometimes', 'array', 'max:40'],
            'removable_ingredients.*' => ['string', 'max:80'],
            'servings' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096'],
            'remove_photo' => ['sometimes', 'boolean'],
            'active' => ['boolean'],
            'available_for_delivery' => ['sometimes', 'boolean'],
        ];
    }
}
