<?php

use App\Models\Branch;
use App\Models\Order;
use App\Models\QrCode;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

/** QR guest — authorized via qr_token + table_id (see GuestBroadcastAuthController). */
Broadcast::channel('guest-order.{orderId}', function ($user, string $orderId) {
    if ($user !== null) {
        return false;
    }

    $token = request()->input('qr_token');
    $tableId = request()->input('table_id');
    if (! is_string($token) || $token === '' || ! is_string($tableId) || strlen($tableId) !== 36) {
        return false;
    }

    $order = Order::query()->whereKey($orderId)->first();
    if ($order === null) {
        return false;
    }

    $qr = QrCode::query()
        ->where('tenant_id', $order->tenant_id)
        ->where('token', $token)
        ->where('table_id', $tableId)
        ->where('is_active', true)
        ->whereNull('invalidated_at')
        ->where(function ($q): void {
            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
        })
        ->first();

    return $qr !== null && (string) $order->table_id === (string) $tableId;
});

Broadcast::channel('branch.{branchId}', function ($user, string $branchId) {
    if (! $user->tenant_id) {
        return false;
    }

    $inTenant = Branch::query()
        ->where('tenant_id', $user->tenant_id)
        ->where('id', $branchId)
        ->exists();

    if (! $inTenant) {
        return false;
    }

    if ($user->branch_id !== null && $user->branch_id !== $branchId) {
        return false;
    }

    return ['id' => $user->id, 'name' => $user->name];
});
