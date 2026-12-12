<?php

namespace App\Events;

use App\Models\Order;
use App\Support\OrderSerializer;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Minimal order payload for QR guests — does not expose full staff/KDS order shape.
 */
class GuestOrderStatusBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Order $order)
    {
        $this->order->loadMissing(['table']);
    }

    /**
     * @return array<int, \Illuminate\Broadcasting\PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('guest-order.'.$this->order->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'guest.order.status';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'order' => OrderSerializer::toGuestStatus($this->order),
        ];
    }
}
