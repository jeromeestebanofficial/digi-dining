<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\StoreCustomerOrderRequest;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderFeedback;
use App\Models\QrCode;
use App\Models\RestaurantTable;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Services\OrderService;
use App\Support\BranchSubdomain;
use App\Support\OrderSerializer;
use App\Support\StorefrontBranchResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerOrderController extends Controller
{
    public function __construct(private readonly OrderService $orders)
    {
    }

    /**
     * @return array{tenant: Tenant, branch: Branch}|null
     */
    private function resolvePublicBranchContext(Request $request, string $subdomain): ?array
    {
        return StorefrontBranchResolver::resolve($request, $subdomain);
    }

    /**
     * GET /v1/storefront/{subdomain}/qr-context
     *
     * Resolve friendly table label for the guest UI (validates QR + table).
     */
    public function qrContext(Request $request, string $subdomain): JsonResponse
    {
        $subdomain = strtolower(trim($subdomain));
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $subdomain)) {
            return response()->json(['message' => 'Invalid subdomain.'], 404);
        }

        $ctx = $this->resolvePublicBranchContext($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }
        /** @var Tenant $tenant */
        $tenant = $ctx['tenant'];
        /** @var Branch $branch */
        $branch = $ctx['branch'];

        $request->validate([
            'qr_token' => ['required', 'string'],
            'table_id' => ['required', 'string', 'size:36'],
        ]);

        $qr = QrCode::query()
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('token', $request->query('qr_token'))
            ->where('table_id', $request->query('table_id'))
            ->where('is_active', true)
            ->whereNull('invalidated_at')
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($qr === null) {
            return response()->json(['message' => 'Invalid table link.'], 404);
        }

        $table = RestaurantTable::query()
            ->where('tenant_id', $tenant->id)
            ->where('id', $qr->table_id)
            ->where('branch_id', $qr->branch_id)
            ->where('is_active', true)
            ->first();

        if ($table === null) {
            return response()->json(['message' => 'Table is inactive.'], 403);
        }
        return response()->json([
            'data' => [
                'table_id'    => $table->id,
                'table_label' => $table->name,
                'branch_id'   => $qr->branch_id,
                'branch_subdomain' => (string) ($branch->storefront_slug ?: BranchSubdomain::fromBranch($branch)),
            ],
        ]);
    }

    /**
     * POST /v1/storefront/{subdomain}/orders
     *
     * Public guest order — validates active QR token + table, server totals order.
     */
    public function store(StoreCustomerOrderRequest $request, string $subdomain): JsonResponse
    {
        $subdomain = strtolower(trim($subdomain));
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $subdomain)) {
            return response()->json(['message' => 'Invalid subdomain.'], 404);
        }

        $ctx = $this->resolvePublicBranchContext($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }
        /** @var Tenant $tenant */
        $tenant = $ctx['tenant'];
        /** @var Branch $branch */
        $branch = $ctx['branch'];

        $qrToken = $request->input('qr_token');
        $tableId = $request->input('table_id');
        $branchId = $request->input('branch_id');
        $checkoutMode = $request->input('checkout_mode');

        if ((string) $branchId !== (string) $branch->id) {
            throw ValidationException::withMessages([
                'branch_id' => ['This table link belongs to a different branch.'],
            ]);
        }

        // Validate payment method is enabled server-side (client cannot bypass this).
        $paymentSettings = TenantSettings::where('tenant_id', $tenant->id)
            ->whereIn('key', ['guest_payment_enable_cashier', 'guest_payment_enable_card'])
            ->get()->pluck('value', 'key');

        if ($checkoutMode === 'counter_cash') {
            $cashierEnabled = ($paymentSettings->get('guest_payment_enable_cashier', 'true') !== 'false');
            if (! $cashierEnabled) {
                throw ValidationException::withMessages([
                    'checkout_mode' => ['Cashier payment is not available for this restaurant.'],
                ]);
            }
        } elseif ($checkoutMode === 'stripe_card') {
            $cardEnabled = ($paymentSettings->get('guest_payment_enable_card', 'false') === 'true');
            if (! $cardEnabled) {
                throw ValidationException::withMessages([
                    'checkout_mode' => ['Card payment is not available for this restaurant.'],
                ]);
            }
        }

        $qr = QrCode::query()
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('token', $qrToken)
            ->where('table_id', $tableId)
            ->where('branch_id', $branchId)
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

        $activeTable = RestaurantTable::query()
            ->where('tenant_id', $tenant->id)
            ->where('id', $tableId)
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->exists();

        if (! $activeTable) {
            throw ValidationException::withMessages([
                'table_id' => ['This table is currently inactive. Please ask staff for a new table.'],
            ]);
        }

        try {
            [$order, $created] = $this->orders->createOrder(
                null,
                (string) $tenant->id,
                $branchId,
                $request->input('type'),
                'qr_customer',
                $request->input('idempotency_key'),
                $request->input('items'),
                $tableId,
                $request->input('note'),
                null,
                null,
                $request->input('type') === 'takeout',
                null,
                true, // always hold until payment confirmed (cashier or card)
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['order' => [$e->getMessage()]]);
        }

        return response()->json([
            'data' => array_merge(OrderSerializer::toArray($order), [
                'checkout_mode' => $checkoutMode,
            ]),
        ], $created ? 201 : 200);
    }

    /**
     * GET /v1/storefront/{subdomain}/orders/{orderId}
     *
     * Poll kitchen / lifecycle status — requires same QR token used to place the order.
     */
    public function show(Request $request, string $subdomain, string $orderId): JsonResponse
    {
        $subdomain = strtolower(trim($subdomain));
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $subdomain)) {
            return response()->json(['message' => 'Invalid subdomain.'], 404);
        }

        $ctx = $this->resolvePublicBranchContext($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }
        /** @var Tenant $tenant */
        $tenant = $ctx['tenant'];
        /** @var Branch $branch */
        $branch = $ctx['branch'];

        $request->validate([
            'qr_token' => ['required', 'string'],
            'table_id' => ['required', 'string', 'size:36'],
        ]);

        $qr = QrCode::query()
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('token', $request->query('qr_token'))
            ->where('table_id', $request->query('table_id'))
            ->where('is_active', true)
            ->whereNull('invalidated_at')
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($qr === null) {
            return response()->json(['message' => 'Invalid table link.'], 403);
        }

        $activeTable = RestaurantTable::query()
            ->where('tenant_id', $tenant->id)
            ->where('id', $request->query('table_id'))
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->exists();

        if (! $activeTable) {
            return response()->json(['message' => 'Table is inactive.'], 403);
        }

        $order = Order::query()
            ->where('tenant_id', $tenant->id)
            ->where('id', $orderId)
            ->where('table_id', $qr->table_id)
            ->first();

        if ($order === null) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        return response()->json([
            'data' => OrderSerializer::toGuestStatus($order),
        ]);
    }

    /**
     * POST /v1/storefront/{subdomain}/orders/{orderId}/feedback
     *
     * Guest-safe feedback submission after ordering.
     */
    public function submitFeedback(Request $request, string $subdomain, string $orderId): JsonResponse
    {
        $subdomain = strtolower(trim($subdomain));
        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $subdomain)) {
            return response()->json(['message' => 'Invalid subdomain.'], 404);
        }

        $ctx = $this->resolvePublicBranchContext($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }
        /** @var Tenant $tenant */
        $tenant = $ctx['tenant'];
        /** @var Branch $branch */
        $branch = $ctx['branch'];

        $request->validate([
            'qr_token' => ['required', 'string'],
            'table_id' => ['required', 'string', 'size:36'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:400'],
        ]);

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
            return response()->json(['message' => 'Invalid table link.'], 403);
        }

        $activeTable = RestaurantTable::query()
            ->where('tenant_id', $tenant->id)
            ->where('id', $request->input('table_id'))
            ->where('branch_id', $branch->id)
            ->where('is_active', true)
            ->exists();

        if (! $activeTable) {
            return response()->json(['message' => 'Table is inactive.'], 403);
        }

        $order = Order::query()
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('id', $orderId)
            ->where('table_id', $request->input('table_id'))
            ->first();

        if ($order === null) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        if ($order->status !== 'served') {
            throw ValidationException::withMessages([
                'rating' => ['Feedback is available after your order is served.'],
            ]);
        }

        if (OrderFeedback::query()->where('order_id', $order->id)->exists()) {
            throw ValidationException::withMessages([
                'rating' => ['Feedback for this order was already submitted.'],
            ]);
        }

        $session = TableSession::query()
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('table_id', $request->input('table_id'))
            ->where('qr_code_id', $qr->id)
            ->where('status', 'active')
            ->where(function ($q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('opened_at')
            ->first();

        if (
            $session !== null &&
            OrderFeedback::query()
                ->where('session_id', $session->id)
                ->where('created_at', '>=', now()->subSeconds(20))
                ->exists()
        ) {
            return response()->json([
                'message' => 'Please wait a few seconds before submitting another feedback.',
            ], 429);
        }

        $comment = trim((string) $request->input('comment', ''));
        $feedback = OrderFeedback::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'order_id' => $order->id,
            'session_id' => $session?->id,
            'rating' => (int) $request->input('rating'),
            'comment' => $comment !== '' ? $comment : null,
            'is_flagged' => false,
        ]);

        return response()->json([
            'data' => [
                'id' => $feedback->id,
                'order_id' => $feedback->order_id,
                'rating' => $feedback->rating,
            ],
            'message' => 'Thank you for your feedback.',
        ], 201);
    }
}
