<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\QrCode;
use App\Models\TenantSettings;
use App\Services\PaymentService;
use App\Support\StorefrontBranchResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class GuestPaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    /**
     * POST /v1/storefront/{subdomain}/orders/{orderId}/payment-intent
     *
     * Guest-safe: create a Stripe payment intent for a stripe_card-mode order.
     * Validated by QR token — no staff auth required.
     */
    public function createIntent(Request $request, string $subdomain, string $orderId): JsonResponse
    {
        $ctx = $this->resolveContext($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }
        ['tenant' => $tenant, 'branch' => $branch] = $ctx;

        $request->validate([
            'qr_token'        => ['required', 'string'],
            'table_id'        => ['required', 'string', 'size:36'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);

        $this->authorizeQr($request, $tenant, $branch);

        $cardEnabled = TenantSettings::where('tenant_id', $tenant->id)
            ->where('key', 'guest_payment_enable_card')
            ->where('value', 'true')
            ->exists();

        if (! $cardEnabled) {
            throw ValidationException::withMessages(['payment' => ['Card payment is not available for this restaurant.']]);
        }

        $order = Order::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('id', $orderId)
            ->where('awaiting_counter_payment', true)
            ->whereNotIn('status', ['canceled', 'voided'])
            ->first();

        if ($order === null) {
            return response()->json(['message' => 'Order not found or already paid.'], 404);
        }

        try {
            $payment = $this->payments->createOrderPaymentIntent(
                $order,
                $request->input('idempotency_key'),
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payment' => [$e->getMessage()]]);
        }

        $clientSecret = $this->payments->getPaymentIntentClientSecret($payment);

        return response()->json([
            'payment_id'    => $payment->id,
            'client_secret' => $clientSecret,
        ], 201);
    }

    /**
     * POST /v1/storefront/{subdomain}/orders/{orderId}/payment-confirm
     *
     * Guest-safe: confirm Stripe payment after client-side completion.
     * Validates QR ownership before confirming.
     */
    public function confirm(Request $request, string $subdomain, string $orderId): JsonResponse
    {
        $ctx = $this->resolveContext($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }
        ['tenant' => $tenant, 'branch' => $branch] = $ctx;

        $request->validate([
            'qr_token'   => ['required', 'string'],
            'table_id'   => ['required', 'string', 'size:36'],
            'payment_id' => ['required', 'string'],
        ]);

        $this->authorizeQr($request, $tenant, $branch);

        $payment = Payment::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('id', $request->input('payment_id'))
            ->where('order_id', $orderId)
            ->where('method', 'stripe')
            ->first();

        if ($payment === null) {
            return response()->json(['message' => 'Payment not found.'], 404);
        }

        try {
            $payment = $this->payments->confirmStripePayment($payment);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payment' => [$e->getMessage()]]);
        }

        return response()->json([
            'status' => $payment->status,
            'paid'   => $payment->status === 'paid',
        ]);
    }

    private function resolveContext(Request $request, string $subdomain): ?array
    {
        $subdomain = strtolower(trim($subdomain));
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $subdomain)) {
            return null;
        }

        return StorefrontBranchResolver::resolve($request, $subdomain);
    }

    private function authorizeQr(Request $request, $tenant, $branch): void
    {
        $qr = QrCode::query()
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('token', $request->input('qr_token'))
            ->where('table_id', $request->input('table_id'))
            ->where('is_active', true)
            ->whereNull('invalidated_at')
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($qr === null) {
            throw ValidationException::withMessages([
                'qr_token' => ['This table link is invalid or expired. Open the menu again from your QR code.'],
            ]);
        }
    }
}
