<?php

namespace App\Http\Controllers\Api\V1\Payment;

use App\Events\PaymentRecorded;
use App\Http\Controllers\Api\V1\Auth\PinController;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Support\ActiveBranch;
use App\Support\OrderSerializer;
use App\Support\SyncConcurrency;
use App\Support\Validation\TenantBranchRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    /**
     * GET /payments?branch_id=&order_id=
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $q = Payment::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->orderByDesc('created_at');

        if ($orderId = $request->query('order_id')) {
            $q->where('order_id', $orderId);
        }

        if ($status = $request->query('status')) {
            $q->where('status', $status);
        }

        return response()->json([
            'data' => $q->limit(200)->get()->map(fn (Payment $p) => self::serialize($p)),
        ]);
    }

    /**
     * GET /payments/{id}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $payment = Payment::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->with('receipt')
            ->findOrFail($id);

        return response()->json(['data' => self::serialize($payment)]);
    }

    /**
     * POST /payments/cash — Record a cash payment (partial amount supported)
     */
    public function recordCash(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'branch_id' => TenantBranchRules::branchId($user),
            'order_id' => ['required', 'uuid'],
            'idempotency_key' => ['required', 'uuid'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
        ]);
        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $order = Order::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($request->input('order_id'));

        // Optional `expected_version` (header `If-Match` or body) — if a peer
        // device already settled this order, return 409 + canonical so the
        // client can drop its pending offline payment row.
        SyncConcurrency::assertVersion(
            $order,
            SyncConcurrency::expectedVersion($request),
            fn ($o) => OrderSerializer::toArray($o),
        );

        $amount = $request->filled('amount') ? (float) $request->input('amount') : null;

        try {
            $payment = $this->payments->recordCashPayment(
                $order,
                $user,
                $request->input('idempotency_key'),
                $amount,
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payment' => [$e->getMessage()]]);
        }

        PaymentRecorded::dispatch($payment);

        return response()->json([
            'data' => self::serialize($payment),
            'message' => 'Cash payment recorded.',
        ], 201);
    }

    /**
     * POST /payments/stripe-intent — Create a Stripe payment intent (partial amount supported)
     */
    public function createIntent(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'branch_id' => TenantBranchRules::branchId($user),
            'order_id' => ['required', 'uuid'],
            'idempotency_key' => ['required', 'uuid'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
        ]);
        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $order = Order::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($request->input('order_id'));

        $amount = $request->filled('amount') ? (float) $request->input('amount') : null;

        try {
            $payment = $this->payments->createOrderPaymentIntent(
                $order,
                $request->input('idempotency_key'),
                $amount,
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payment' => [$e->getMessage()]]);
        }

        $clientSecret = $this->payments->getPaymentIntentClientSecret($payment);

        return response()->json([
            'data' => self::serialize($payment),
            'client_secret' => $clientSecret,
        ], 201);
    }

    /**
     * POST /payments/{id}/confirm — Confirm after Stripe client-side confirmation
     */
    public function confirm(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $payment = Payment::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($id);

        try {
            $payment = $this->payments->confirmStripePayment($payment);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['payment' => [$e->getMessage()]]);
        }

        return response()->json(['data' => self::serialize($payment)]);
    }

    /**
     * POST /payments/{id}/refund — Issue a refund (cash ledger or Stripe).
     */
    public function refund(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'branch_id' => TenantBranchRules::branchId($user),
            'reason' => ['required', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'pin' => ['required', 'string', 'digits:6'],
        ]);

        if ($pinError = PinController::verifyForAction($user, (string) $request->input('pin'))) {
            return response()->json(['message' => $pinError, 'error_code' => 'pin_required'], 403);
        }

        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $payment = Payment::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($id);

        try {
            $refund = $this->payments->refundPayment(
                $payment,
                $user,
                $request->filled('amount') ? (float) $request->input('amount') : null,
                (string) $request->input('reason'),
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['refund' => [$e->getMessage()]]);
        }

        AuditLog::record('payments.refund.pin_verified', 'payments', $id, null, [
            'user_id' => $user->id,
            'amount' => $refund->amount ?? null,
        ]);

        return response()->json([
            'data' => [
                'id' => $refund->id,
                'amount' => $refund->amount,
                'status' => $refund->status,
                'payment_id' => $refund->payment_id,
            ],
        ], 201);
    }

    /**
     * GET /payments/order/{orderId} — Get payment status for a specific order
     */
    public function forOrder(Request $request, string $orderId): JsonResponse
    {
        $user = $request->user();
        $request->validate(['branch_id' => TenantBranchRules::branchId($user)]);
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id'));

        $order = Order::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->findOrFail($orderId);

        $payment = $this->payments->getOrderPayment($order);

        return response()->json([
            'data' => $payment ? self::serialize($payment) : null,
        ]);
    }

    private static function serialize(Payment $p): array
    {
        // The server is canonical: any payment we return here has been accepted.
        // The client uses this to flip its local `pending_confirmation` row to `confirmed`.
        $confirmationStatus = match ($p->status) {
            'paid', 'partially_refunded', 'refunded' => 'confirmed',
            'pending' => 'pending_confirmation',
            'failed' => 'failed',
            default => 'pending_confirmation',
        };

        return [
            'id' => $p->id,
            'order_id' => $p->order_id,
            'method' => $p->method,
            'status' => $p->status,
            'confirmation_status' => $confirmationStatus,
            'amount' => $p->amount,
            'currency' => $p->currency,
            'stripe_payment_intent_id' => $p->stripe_payment_intent_id,
            'idempotency_key' => $p->idempotency_key,
            'receipt_sent' => $p->receipt_sent,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
            'version' => (int) ($p->version ?? 0),
            'receipt' => $p->relationLoaded('receipt') && $p->receipt ? [
                'id' => $p->receipt->id,
                'receipt_number' => $p->receipt->receipt_number,
                'pdf_path' => $p->receipt->pdf_path,
                'emailed_to' => $p->receipt->emailed_to,
            ] : null,
        ];
    }
}
