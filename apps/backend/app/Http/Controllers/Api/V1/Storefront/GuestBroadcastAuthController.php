<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\QrCode;
use App\Support\StorefrontBranchResolver;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use JsonException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class GuestBroadcastAuthController extends Controller
{
    /**
     * POST /v1/storefront/{subdomain}/broadcasting/auth
     *
     * Authorizes Echo/Reverb private channel `guest-order.{orderId}` using QR token + table_id.
     *
     * We cannot use {@see Broadcast::auth()}: Laravel's PusherBroadcaster requires an authenticated
     * user for any `private-*` channel before channel callbacks run. Guests have no Sanctum user, so
     * that path always throws AccessDeniedHttpException. After validating the guest, we sign the
     * channel with the Pusher SDK (same output as a passing private channel auth).
     */
    public function __invoke(Request $request, string $subdomain): JsonResponse
    {
        $subdomain = strtolower(trim($subdomain));
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $subdomain)) {
            return response()->json(['message' => 'Invalid subdomain.'], 404);
        }

        $request->validate([
            'channel_name' => ['required', 'string'],
            'socket_id'    => ['required', 'string'],
            'qr_token'     => ['required', 'string'],
            'table_id'     => ['required', 'string', 'size:36'],
        ]);

        $ctx = StorefrontBranchResolver::resolve($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }
        /** @var Tenant $tenant */
        $tenant = $ctx['tenant'];
        /** @var Branch $branch */
        $branch = $ctx['branch'];

        $channelName = (string) $request->input('channel_name');
        if (! preg_match('/^private-guest-order\.([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i', $channelName, $m)) {
            throw new AccessDeniedHttpException('Invalid channel.');
        }

        $orderId = $m[1];
        $order = Order::query()->whereKey($orderId)->first();
        if (
            $order === null
            || (string) $order->tenant_id !== (string) $tenant->id
            || (string) $order->branch_id !== (string) $branch->id
        ) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        $token = (string) $request->input('qr_token');
        $tableId = (string) $request->input('table_id');

        $qr = QrCode::query()
            ->where('tenant_id', $order->tenant_id)
            ->where('branch_id', $branch->id)
            ->where('token', $token)
            ->where('table_id', $tableId)
            ->where('is_active', true)
            ->whereNull('invalidated_at')
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($qr === null || (string) $order->table_id !== (string) $tableId) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        $broadcaster = Broadcast::connection();

        if (! $broadcaster instanceof PusherBroadcaster) {
            return response()->json(['message' => 'Broadcasting driver does not support this endpoint.'], 500);
        }

        $pusher = $broadcaster->getPusher();
        $authJson = $pusher->socket_auth($channelName, (string) $request->input('socket_id'));

        try {
            /** @var array{auth: string}|array{auth: string, channel_data?: string} $payload */
            $payload = json_decode($authJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Could not sign channel.'], 500);
        }

        return response()->json($payload);
    }
}
