<?php

namespace App\Actions\Menu;

use App\Models\Menu\Product;

class ToggleProductDeliveryAction
{
    public function execute(Product $product): Product
    {
        $product->update([
            'available_for_delivery' => ! $product->available_for_delivery,
        ]);

        return $product->fresh();
    }
}
