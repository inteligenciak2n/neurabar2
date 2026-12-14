<?php

namespace App\Events\Kitchen;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Notifies kitchen/attendance screens that items (or a whole order) were cancelled.
 * Carries only identifiers because the order may no longer exist when the event is queued.
 */
class OrderItemsCancelled implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;

    public string $broadcastQueue = 'broadcasts';

    public function __construct(public string $venueId, public string $orderId) {}

    public function broadcastAs(): string
    {
        return 'OrderStatusUpdated';
    }

    /** @return array<int, Channel|PrivateChannel> */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("venue.{$this->venueId}.kitchen"),
        ];
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'status' => 'cancelled',
        ];
    }
}
