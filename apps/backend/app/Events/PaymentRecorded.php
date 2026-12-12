<?php

namespace App\Events;

use App\Models\Payment;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PaymentRecorded implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public array $payload;

    public function __construct(public Payment $payment)
    {
        $this->payment->loadMissing('receipt');
        $this->payload = $this->buildPayload();
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('branch.'.$this->payment->branch_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'payment.recorded';
    }

    public function broadcastWith(): array
    {
        return ['payment' => $this->payload];
    }

    private function buildPayload(): array
    {
        $p = $this->payment;
        $confirmationStatus = match ($p->status) {
            'paid', 'partially_refunded', 'refunded' => 'confirmed',
            'pending' => 'pending_confirmation',
            'failed' => 'failed',
            default => 'pending_confirmation',
        };

        return [
            'id' => $p->id,
            'order_id' => $p->order_id,
            'branch_id' => $p->branch_id,
            'method' => $p->method,
            'status' => $p->status,
            'confirmation_status' => $confirmationStatus,
            'amount' => $p->amount,
            'currency' => $p->currency,
            'idempotency_key' => $p->idempotency_key,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
            'version' => (int) ($p->version ?? 0),
            'receipt' => $p->relationLoaded('receipt') && $p->receipt ? [
                'id' => $p->receipt->id,
                'receipt_number' => $p->receipt->receipt_number,
            ] : null,
        ];
    }
}
