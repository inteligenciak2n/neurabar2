<?php

namespace App\Http\Controllers\Orders;

use App\Actions\Kitchen\UpdateItemStatusAction;
use App\Actions\Orders\DeleteOrderItemAction;
use App\Http\Controllers\Controller;
use App\Models\Orders\OrderItem;
use App\Models\Settings\PreparationStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class OrderItemController extends Controller
{
    public function markReady(OrderItem $item, UpdateItemStatusAction $action): RedirectResponse
    {
        $status = PreparationStatus::query()
            ->where('venue_id', app('tenant')->id)
            ->where('is_final', true)
            ->orderBy('sort_order')
            ->first();

        if ($status === null) {
            throw ValidationException::withMessages([
                'item' => 'No ready status is configured for this venue.',
            ]);
        }

        $action->execute($item, $status->id);

        return back();
    }

    public function destroy(OrderItem $item, DeleteOrderItemAction $action): RedirectResponse
    {
        $action->execute($item);

        return back();
    }
}
