<?php

namespace App\Services;

use App\Events\GuestOrderStatusBroadcast;
use App\Events\OrderLifecycleUpdated;
use App\Models\BranchSettings;
use App\Models\DiscountCode;
use App\Models\KdsBumpLog;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Modifier;
use App\Models\Order;
use App\Models\OrderDiscount;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderItemVariant as OrderLineVariant;
use App\Models\OrderStatusHistory;
use App\Models\OrderTax;
use App\Models\TableSession;
use App\Models\TaxGroup;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\PaidOrderGuard;
use App\Support\UserNotificationTypes;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class OrderService
{
    /** @var array<string, string> */
    private const FORWARD_STATUS = [
        'received' => 'preparing',
        'preparing' => 'ready',
        'ready' => 'served',
    ];

    public function findForTenantBranch(Order $order, string $tenantId, string $branchId): void
    {
        if ($order->tenant_id !== $tenantId || $order->branch_id !== $branchId) {
            abort(404, 'Order not found.');
        }
    }

    /**
     * @param  array<int, array{menu_item_id: string, quantity: int, variant_id?: ?string, modifier_ids?: array<int, string>, note?: ?string}>  $lines
     * @return array{0: Order, 1: bool} Order and whether it was newly created (false when idempotent replay)
     */
    public function createOrder(
        ?User $user,
        string $tenantId,
        string $branchId,
        string $type,
        string $source,
        string $idempotencyKey,
        array $lines,
        ?string $tableId,
        ?string $note,
        ?string $discountCode = null,
        ?array $manualDiscount = null,
        bool $isTakeaway = false,
        ?string $sessionId = null,
        bool $awaitingCounterPayment = false,
        ?string $clientUuid = null,
    ): array {
        $existing = Order::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            $this->findForTenantBranch($existing, $tenantId, $branchId);

            return [$existing->load(['items.modifiers', 'items.variants']), false];
        }

        if ($lines === []) {
            throw new InvalidArgumentException('At least one line item is required.');
        }

        if ($manualDiscount !== null && $user === null) {
            throw new InvalidArgumentException('Manual discounts require staff authentication.');
        }

        $created = DB::transaction(function () use ($user, $tenantId, $branchId, $type, $source, $idempotencyKey, $lines, $tableId, $note, $discountCode, $manualDiscount, $sessionId, $awaitingCounterPayment, $clientUuid) {
            $resolvedSessionId = $sessionId;
            if ($resolvedSessionId === null && $tableId !== null && $source === 'pos' && $type === 'dine_in') {
                if ($user === null) {
                    throw new InvalidArgumentException('Staff authentication is required for dine-in orders tied to a table.');
                }
                $resolvedSessionId = app(TableSessionService::class)->ensureActiveSession($tenantId, $branchId, $tableId, $user);
            }

            $prepared = [];

            foreach ($lines as $line) {
                $menuItem = MenuItem::query()
                    ->where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)
                    ->where('id', $line['menu_item_id'])
                    ->where('is_active', true)
                    ->firstOrFail();

                if ($menuItem->is_out_of_stock) {
                    throw new InvalidArgumentException("Item \"{$menuItem->name}\" is out of stock.");
                }

                $qty = (int) $line['quantity'];
                if ($qty < 1 || $qty > 255) {
                    throw new InvalidArgumentException('Invalid quantity.');
                }

                $variantId = $line['variant_id'] ?? null;
                $unit = (string) $menuItem->base_price;
                $variant = null;

                if ($variantId) {
                    $variant = MenuItemVariant::query()
                        ->where('menu_item_id', $menuItem->id)
                        ->where('id', $variantId)
                        ->where('is_active', true)
                        ->firstOrFail();
                    $unit = (string) $variant->price;
                }

                $menuItem->load('modifierGroups');
                $modifierIds = $line['modifier_ids'] ?? [];
                $modifierRows = $this->resolveModifiersForItem($menuItem, $modifierIds);

                $modifiersSum = $modifierRows->sum('price_adjustment');
                $lineUnit = round((float) $unit + (float) $modifiersSum, 2);
                $lineTotal = round($lineUnit * $qty, 2);

                $prepared[] = [
                    'line' => $line,
                    'menuItem' => $menuItem,
                    'variant' => $variant,
                    'modifierRows' => $modifierRows,
                    'qty' => $qty,
                    'lineUnit' => $lineUnit,
                    'lineTotal' => $lineTotal,
                ];
            }

            $subtotal = round(array_sum(array_map(fn ($p) => $p['lineTotal'], $prepared)), 2);

            // Apply discount
            $discountAmount = 0.0;
            $resolvedDiscount = null;

            if ($discountCode) {
                $resolvedDiscount = DiscountCode::where('tenant_id', $tenantId)
                    ->where('code', strtoupper(trim($discountCode)))
                    ->first();

                if ($resolvedDiscount && $resolvedDiscount->isUsable($branchId, (float) $subtotal)) {
                    $discountAmount = $resolvedDiscount->calculateDeduction((float) $subtotal);
                    $resolvedDiscount->increment('uses_count');
                }
            } elseif ($manualDiscount) {
                $mType = $manualDiscount['type'] ?? 'fixed';
                $mValue = (float) ($manualDiscount['value'] ?? 0);
                if ($mType === 'percentage') {
                    $discountAmount = round((float) $subtotal * $mValue / 100, 2);
                } else {
                    $discountAmount = min($mValue, (float) $subtotal);
                }
            }

            $afterDiscount = round((float) $subtotal - $discountAmount, 2);

            // Determine tax mode: per-item (group or legacy rate) vs branch-wide
            $useMenuItemTax = collect($prepared)->contains(
                fn ($p) => $p['menuItem']->tax_group_id || $p['menuItem']->tax_rate_id
            );

            $totalTax = 0.0;
            $taxBreakdown = [];

            if ($useMenuItemTax) {
                // Pre-load all referenced tax groups (with active rates) and legacy rates
                $groupIds = collect($prepared)->pluck('menuItem.tax_group_id')->filter()->unique()->values()->all();
                $taxGroupsById = TaxGroup::with(['rates' => fn ($q) => $q->where('is_active', true)])
                    ->whereIn('id', $groupIds)
                    ->where('tenant_id', $tenantId)
                    ->get()
                    ->keyBy('id');

                $rateIds = collect($prepared)->pluck('menuItem.tax_rate_id')->filter()->unique()->values()->all();
                $ratesById = TaxRate::where('tenant_id', $tenantId)
                    ->whereIn('id', $rateIds)
                    ->where('is_active', true)
                    ->get()
                    ->keyBy('id');

                $amountByRateId = [];

                foreach ($prepared as $p) {
                    $menuItem = $p['menuItem'];
                    $lineDisc = $subtotal > 0 ? round((float) $p['lineTotal'] / (float) $subtotal * $discountAmount, 2) : 0.0;
                    $taxableBase = max(0.0, round((float) $p['lineTotal'] - $lineDisc, 2));

                    // Resolve which rates apply: tax group takes precedence over legacy rate
                    $applicableRates = [];
                    if ($menuItem->tax_group_id && isset($taxGroupsById[$menuItem->tax_group_id])) {
                        $applicableRates = $taxGroupsById[$menuItem->tax_group_id]->rates->all();
                    } elseif ($menuItem->tax_rate_id && isset($ratesById[$menuItem->tax_rate_id])) {
                        $applicableRates = [$ratesById[$menuItem->tax_rate_id]];
                    }

                    foreach ($applicableRates as $tr) {
                        if (! $tr->appliesTo($type)) {
                            continue;
                        }

                        $amt = $tr->type === 'exclusive'
                            ? round($taxableBase * (float) $tr->rate, 2)
                            : round($taxableBase - ($taxableBase / (1 + (float) $tr->rate)), 2);

                        if (! isset($amountByRateId[$tr->id])) {
                            $amountByRateId[$tr->id] = ['tax_rate' => $tr, 'amount' => 0.0];
                        }
                        $amountByRateId[$tr->id]['amount'] += $amt;
                    }
                }

                $taxBreakdown = array_values($amountByRateId);
                $totalTax = round(array_sum(array_map(fn ($b) => $b['amount'], $taxBreakdown)), 2);

                $hasInclusive = collect($taxBreakdown)->contains(fn ($b) => $b['tax_rate']->type === 'inclusive');
                $exclusiveTax = collect($taxBreakdown)->filter(fn ($b) => $b['tax_rate']->type === 'exclusive')->sum('amount');
                $totalAmount = round($afterDiscount + $exclusiveTax, 2);
                if (! $hasInclusive) {
                    $totalAmount = round($afterDiscount + $totalTax, 2);
                }
            } else {
                // Branch-wide mode: apply all active branch rates filtered by order type
                $taxRates = TaxRate::where('tenant_id', $tenantId)
                    ->where('branch_id', $branchId)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get();

                if ($taxRates->isEmpty()) {
                    $fallbackRate = (float) config('pos.default_tax_rate', 0);
                    if ($fallbackRate > 0) {
                        $totalTax = round($afterDiscount * $fallbackRate, 2);
                    }
                } else {
                    foreach ($taxRates as $tr) {
                        if (! $tr->appliesTo($type)) {
                            continue;
                        }

                        $amt = $tr->type === 'exclusive'
                            ? round($afterDiscount * (float) $tr->rate, 2)
                            : round($afterDiscount - ($afterDiscount / (1 + (float) $tr->rate)), 2);

                        $totalTax += $amt;
                        $taxBreakdown[] = ['tax_rate' => $tr, 'amount' => $amt];
                    }
                }

                $allExclusive = $taxRates->isNotEmpty() && $taxRates->every(fn ($t) => $t->type === 'exclusive');
                $hasInclusive = $taxRates->contains(fn ($t) => $t->type === 'inclusive');
                $exclusiveTax = collect($taxBreakdown)->filter(fn ($b) => $b['tax_rate']->type === 'exclusive')->sum('amount');
                $totalAmount = $hasInclusive
                    ? round($afterDiscount + $exclusiveTax, 2)
                    : round($afterDiscount + $totalTax, 2);
            }

            // Resolve branch currency and tenant base currency for FX stamping
            $branchRow = DB::table('branches')->where('id', $branchId)->first(['currency', 'exchange_rate_strategy', 'currency_locked_at']);
            $tenantRow = DB::table('tenants')->where('id', $tenantId)->first(['currency', 'base_currency']);
            $branchCcy = strtoupper((string) ($branchRow?->currency ?? ''));
            $baseCcy = strtoupper((string) ($tenantRow?->base_currency ?? $tenantRow?->currency ?? $branchCcy));
            $strategy = $branchRow?->exchange_rate_strategy ?? 'per_transaction';

            $fxService = app(ExchangeRateService::class);
            $fxResult = $branchCcy && $baseCcy
                ? $fxService->getRateForStrategy($branchCcy, $baseCcy, $strategy)
                : null;

            $fxRate = $fxResult['rate'] ?? null;
            $fxStale = $fxResult['is_stale'] ?? false;
            $amountBase = ($fxRate !== null)
                ? round($totalAmount * $fxRate, 4)
                : null;

            // Lock currency on first order if not already locked
            if ($branchRow && $branchRow->currency_locked_at === null) {
                DB::table('branches')->where('id', $branchId)->update(['currency_locked_at' => now()]);
            }

            $order = new Order([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'table_id' => $tableId,
                'session_id' => $resolvedSessionId,
                'created_by' => $user?->id,
                'order_number' => $this->nextOrderNumber($branchId),
                'type' => $type,
                'status' => 'received',
                'source' => $source,
                'subtotal' => number_format((float) $subtotal, 2, '.', ''),
                'tax_amount' => number_format($totalTax, 2, '.', ''),
                'discount_amount' => number_format($discountAmount, 2, '.', ''),
                'total_amount' => number_format($totalAmount, 2, '.', ''),
                'branch_currency' => $branchCcy ?: null,
                'exchange_rate_to_base' => $fxRate,
                'base_currency' => $fxRate !== null ? $baseCcy : null,
                'amount_base' => $amountBase,
                'fx_rate_stale' => $fxStale,
                'note' => $note,
                'idempotency_key' => $idempotencyKey,
                'recalculated_at' => now(),
                'kitchen_accepted_at' => null,
                'awaiting_counter_payment' => $awaitingCounterPayment,
            ]);
            if ($clientUuid !== null) {
                $order->id = $clientUuid;
            }
            $order->save();

            foreach ($prepared as $p) {
                $menuItem = $p['menuItem'];
                $modifierRows = $p['modifierRows'];
                $variant = $p['variant'];
                $line = $p['line'];
                $qty = $p['qty'];
                $lineUnit = $p['lineUnit'];
                $lineTotal = $p['lineTotal'];

                $orderItem = OrderItem::create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'order_id' => $order->id,
                    'menu_item_id' => $menuItem->id,
                    'tax_rate_id' => $menuItem->tax_rate_id,
                    'tax_group_id' => $menuItem->tax_group_id,
                    'prep_station' => $menuItem->prep_station,
                    'name' => $menuItem->name,
                    'unit_price' => number_format($lineUnit, 2, '.', ''),
                    'quantity' => $qty,
                    'line_total' => number_format($lineTotal, 2, '.', ''),
                    'note' => $line['note'] ?? null,
                    'status' => 'pending',
                ]);

                foreach ($modifierRows as $mod) {
                    OrderItemModifier::create([
                        'tenant_id' => $tenantId,
                        'order_item_id' => $orderItem->id,
                        'modifier_id' => $mod->id,
                        'name' => $mod->name,
                        'price_adjustment' => $mod->price_adjustment,
                    ]);
                }

                if ($variant !== null) {
                    OrderLineVariant::create([
                        'tenant_id' => $tenantId,
                        'order_item_id' => $orderItem->id,
                        'variant_id' => $variant->id,
                        'name' => $variant->name,
                        'price' => $variant->price,
                    ]);
                }
            }

            // Record tax breakdown
            foreach ($taxBreakdown as $tb) {
                OrderTax::create([
                    'tenant_id' => $tenantId,
                    'order_id' => $order->id,
                    'tax_rate_id' => $tb['tax_rate']->id,
                    'name' => $tb['tax_rate']->name,
                    'rate' => $tb['tax_rate']->rate,
                    'amount' => number_format($tb['amount'], 2, '.', ''),
                ]);
            }

            // Record discount
            if ($discountAmount > 0) {
                OrderDiscount::create([
                    'tenant_id' => $tenantId,
                    'order_id' => $order->id,
                    'discount_code_id' => $resolvedDiscount?->id,
                    'type' => $resolvedDiscount ? $resolvedDiscount->type : ($manualDiscount['type'] ?? 'manual'),
                    'value' => $resolvedDiscount ? $resolvedDiscount->value : ($manualDiscount['value'] ?? $discountAmount),
                    'amount_deducted' => number_format($discountAmount, 2, '.', ''),
                    'applied_by' => $user?->id,
                ]);
            }

            $this->logStatus($order, null, 'received', $user?->id, null);
            $order->load(['items.modifiers', 'items.variants']);

            if (! $awaitingCounterPayment) {
                $inventory = app(InventoryService::class);
                $inventory->assertSufficientStockForOrder($order);
                $inventory->deductForOrder($order);

                OrderLifecycleUpdated::dispatch($order);
                if ($order->source === 'qr_customer') {
                    GuestOrderStatusBroadcast::dispatch($order);
                }
            }

            return $order;
        });

        return [$created, true];
    }

    public function transitionStatus(Order $order, string $toStatus, User $user): Order
    {
        $from = $order->status;

        if ($from === $toStatus) {
            return $order;
        }

        if ($from === 'canceled' || $from === 'voided' || $from === 'served') {
            throw new InvalidArgumentException('Order cannot change status from its current state.');
        }

        if ($toStatus === 'canceled') {
            throw new InvalidArgumentException('Use the cancel endpoint to cancel an order.');
        }

        $expectedNext = self::FORWARD_STATUS[$from] ?? null;
        if ($expectedNext !== $toStatus) {
            throw new InvalidArgumentException("Invalid status transition from {$from} to {$toStatus}.");
        }

        return DB::transaction(function () use ($order, $from, $toStatus, $user) {
            $kitchenAccepted = $order->kitchen_accepted_at;
            if ($toStatus === 'preparing' && $kitchenAccepted === null) {
                $kitchenAccepted = now();
            }

            $order->update([
                'status' => $toStatus,
                'kitchen_accepted_at' => $kitchenAccepted,
            ]);

            $this->syncLineStatuses($order, $toStatus);
            $this->logStatus($order, $from, $toStatus, $user->id, null);

            if ($from === 'ready' && $toStatus === 'served') {
                KdsBumpLog::create([
                    'tenant_id' => $order->tenant_id,
                    'branch_id' => $order->branch_id,
                    'order_id' => $order->id,
                    'bumped_by' => $user->id,
                    'bumped_at' => now(),
                ]);
                $this->maybeAutoStartTimer($order);
            }

            $order->load(['items.modifiers', 'items.variants']);
            OrderLifecycleUpdated::dispatch($order);
            if ($order->source === 'qr_customer') {
                GuestOrderStatusBroadcast::dispatch($order);
            }

            // Notify managers/owners when kitchen marks order as ready.
            if ($toStatus === 'ready') {
                app(UserNotificationDeliveryService::class)->notifyTenantManagers(
                    (string) $order->tenant_id,
                    (string) $order->branch_id,
                    UserNotificationTypes::ORDER_READY,
                    "Order #{$order->order_number} is ready",
                    "The kitchen has marked Order #{$order->order_number} as ready for serving.",
                    ['order_id' => $order->id, 'deep_link' => '/orders/'.$order->id],
                );
            }

            return $order;
        });
    }

    /**
     * Advance to the next lifecycle status (KDS one-tap).
     */
    public function advanceToNextStatus(Order $order, User $user): Order
    {
        $next = self::FORWARD_STATUS[$order->status] ?? null;
        if ($next === null) {
            throw new InvalidArgumentException('No further status to advance to.');
        }

        return $this->transitionStatus($order, $next, $user);
    }

    public function cancelOrder(Order $order, User $user, string $reason, bool $markAsWasted): Order
    {
        if ($order->status !== 'received') {
            throw new InvalidArgumentException('Only orders still in Received can be canceled.');
        }

        if ($order->kitchen_accepted_at !== null) {
            throw new InvalidArgumentException('This order has already been accepted by the kitchen.');
        }

        $order->loadMissing(['payments.refunds']);
        if (PaidOrderGuard::isLocked($order)) {
            throw new InvalidArgumentException('Order has been paid. Please issue a refund before canceling.');
        }

        return DB::transaction(function () use ($order, $user, $reason, $markAsWasted) {
            $from = $order->status;
            $inventory = app(InventoryService::class);
            if ($markAsWasted) {
                $inventory->finalizeOrderDeductionAsWaste($order, 'cancel');
            } else {
                $inventory->restoreInventoryAfterOrderCancel($order, $user);
            }
            $order->update(['status' => 'canceled']);
            $this->syncLineStatuses($order, 'canceled');
            $this->logStatus($order, $from, 'canceled', $user->id, $reason);
            $order->load(['items.modifiers', 'items.variants']);
            OrderLifecycleUpdated::dispatch($order);
            if ($order->source === 'qr_customer') {
                GuestOrderStatusBroadcast::dispatch($order);
            }

            return $order;
        });
    }

    public function kdsQueue(string $branchId, string $tenantId): EloquentCollection
    {
        return Order::query()
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branchId)
            ->where('awaiting_counter_payment', false)
            ->whereIn('status', ['received', 'preparing', 'ready'])
            ->with(['items.modifiers', 'items.variants'])
            ->orderBy('created_at')
            ->get();
    }

    /**
     * After cash/card payment at POS for a QR guest order held until payment — send to kitchen and notify guest.
     */
    public function releaseGuestCounterOrderAfterPayment(Order $order): void
    {
        if (! $order->awaiting_counter_payment) {
            return;
        }

        DB::transaction(function () use ($order) {
            $order->refresh();
            if (! $order->awaiting_counter_payment) {
                return;
            }

            $order->load(['items.modifiers', 'items.variants']);
            $inventory = app(InventoryService::class);
            $inventory->assertSufficientStockForOrder($order);
            $inventory->deductForOrder($order);

            $order->update(['awaiting_counter_payment' => false]);
            $order->refresh();

            OrderLifecycleUpdated::dispatch($order);
            if ($order->source === 'qr_customer') {
                GuestOrderStatusBroadcast::dispatch($order);
            }
        });
    }

    private function nextOrderNumber(string $branchId): string
    {
        $prefix = now()->format('Ymd');
        $count = Order::query()
            ->where('branch_id', $branchId)
            ->where('order_number', 'like', $prefix.'-%')
            ->count();

        return $prefix.'-'.str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<int, string>  $modifierIds
     */
    private function resolveModifiersForItem(MenuItem $menuItem, array $modifierIds): EloquentCollection
    {
        if ($modifierIds === []) {
            return new EloquentCollection([]);
        }

        $groupIds = $menuItem->modifierGroups()->pluck('modifier_groups.id');

        $modifiers = Modifier::query()
            ->whereIn('id', $modifierIds)
            ->whereIn('modifier_group_id', $groupIds)
            ->where('is_active', true)
            ->get();

        if ($modifiers->count() !== count(array_unique($modifierIds))) {
            throw new InvalidArgumentException('One or more modifiers are invalid for this item.');
        }

        $countsByGroup = $modifiers->groupBy('modifier_group_id');

        foreach ($menuItem->modifierGroups as $group) {
            $n = $countsByGroup->get($group->id, new EloquentCollection([]))->count();
            if ($group->is_required && $n < $group->min_selections) {
                throw new InvalidArgumentException("Modifier group \"{$group->name}\" requires at least {$group->min_selections} selection(s).");
            }
            if ($n > $group->max_selections) {
                throw new InvalidArgumentException("Modifier group \"{$group->name}\" allows at most {$group->max_selections} selection(s).");
            }
        }

        return $modifiers;
    }

    private function maybeAutoStartTimer(Order $order): void
    {
        if (! $order->session_id || ! $order->table_id) {
            return;
        }

        $branchId = $order->branch_id;

        // Fetch all three settings in one query instead of three separate lookups.
        $settings = BranchSettings::where('branch_id', $branchId)
            ->whereIn('key', ['seat_timer_enabled', 'seat_timer_auto_start_on_served', 'seat_timer_limit_minutes'])
            ->pluck('value', 'key');

        if ($settings->get('seat_timer_enabled') !== 'true' || $settings->get('seat_timer_auto_start_on_served') !== 'true') {
            return;
        }

        $session = TableSession::where('id', $order->session_id)
            ->where('status', 'active')
            ->first();

        if (! $session || $session->seat_timer_started_at !== null) {
            return;
        }

        $minutes = (int) ($settings->get('seat_timer_limit_minutes') ?? 0);
        $deadline = $minutes > 0 ? now()->addMinutes($minutes) : null;

        $session->update([
            'seat_timer_started_at' => now(),
            'seat_timer_deadline_at' => $deadline,
        ]);
    }

    private function logStatus(Order $order, ?string $from, string $to, ?int $changedBy, ?string $reason): void
    {
        OrderStatusHistory::create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $changedBy,
            'reason' => $reason,
        ]);
    }

    public function voidOrder(Order $order, User $user, string $reason, bool $markAsWasted): Order
    {
        $voidableStatuses = ['received', 'preparing', 'ready', 'served'];

        if (! in_array($order->status, $voidableStatuses, true)) {
            throw new InvalidArgumentException('Order cannot be voided from its current status.');
        }

        // Cancel path is for received + not kitchen-accepted; void covers the rest
        if ($order->status === 'received' && $order->kitchen_accepted_at === null) {
            throw new InvalidArgumentException('Order has not been accepted by the kitchen yet. Use cancel instead.');
        }

        // Block void if any captured payment still has unrefunded balance (same rule as cancel).
        $order->loadMissing(['payments.refunds']);
        if (PaidOrderGuard::isLocked($order)) {
            throw new InvalidArgumentException('Order has been paid. Please issue a refund before voiding.');
        }

        return DB::transaction(function () use ($order, $user, $reason, $markAsWasted) {
            $from = $order->status;
            $inventory = app(InventoryService::class);
            if ($markAsWasted) {
                $inventory->finalizeOrderDeductionAsWaste($order, 'void');
            } else {
                $inventory->restoreInventoryAfterOrderCancel($order, $user);
            }
            $order->update(['status' => 'voided']);
            $this->syncLineStatuses($order, 'voided');
            $this->logStatus($order, $from, 'voided', $user->id, $reason);
            $order->load(['items.modifiers', 'items.variants']);
            OrderLifecycleUpdated::dispatch($order);
            if ($order->source === 'qr_customer') {
                GuestOrderStatusBroadcast::dispatch($order);
            }

            // Notify managers/owners of the void.
            app(UserNotificationDeliveryService::class)->notifyTenantManagers(
                (string) $order->tenant_id,
                (string) $order->branch_id,
                UserNotificationTypes::ORDER_VOIDED,
                "Order #{$order->order_number} voided",
                "Order #{$order->order_number} was voided (was '{$from}'). Reason: {$reason}",
                ['order_id' => $order->id, 'deep_link' => '/orders/'.$order->id],
            );

            return $order;
        });
    }

    private function syncLineStatuses(Order $order, string $orderStatus): void
    {
        $lineStatus = match ($orderStatus) {
            'received' => 'pending',
            'preparing' => 'preparing',
            'ready' => 'ready',
            'served' => 'served',
            'canceled' => 'voided',
            'voided' => 'voided',
            default => 'pending',
        };

        $order->items()->update(['status' => $lineStatus]);
    }
}
