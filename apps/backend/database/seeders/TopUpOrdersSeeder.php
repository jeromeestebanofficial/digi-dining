<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tops up every branch with 14 more days of fresh orders
 * using ALL current menu items (including newly added ones).
 *
 * Skips demo tenants. Safe to re-run — uses unique idempotency keys.
 */
class TopUpOrdersSeeder extends Seeder
{
    private Carbon $now;
    private const SKIP_SLUGS = ['burger-palace', 'sushi-world'];

    public function __construct()
    {
        $this->now = Carbon::now();
    }

    public function run(): void
    {
        $this->command->info('⬆  Topping up orders for all branches...');

        $branches = DB::table('branches as b')
            ->join('tenants as t', 't.id', '=', 'b.tenant_id')
            ->whereNotIn('t.slug', self::SKIP_SLUGS)
            ->whereNull('b.deleted_at')
            ->select('b.id as branch_id', 'b.name as branch_name', 't.id as tenant_id', 't.name as tenant_name')
            ->get();

        foreach ($branches as $branch) {
            $menuItems = DB::table('menu_items')
                ->where('branch_id', $branch->branch_id)
                ->whereNull('deleted_at')
                ->where('is_active', 1)
                ->select('id', 'name', 'base_price as price')
                ->get()
                ->map(fn($r) => (array) $r)
                ->toArray();

            if (empty($menuItems)) {
                $this->command->warn("  {$branch->branch_name}: no menu items — skipping");
                continue;
            }

            $staffIds = DB::table('users')
                ->where('tenant_id', $branch->tenant_id)
                ->whereNull('deleted_at')
                ->pluck('id')
                ->toArray();

            $tableIds = DB::table('tables')
                ->where('branch_id', $branch->branch_id)
                ->whereNull('deleted_at')
                ->pluck('id')
                ->toArray();

            $this->command->info("  {$branch->branch_name}: {$branch->tenant_name} ({$this->count($menuItems)} items)");
            $this->generateTopUpOrders($branch->tenant_id, $branch->branch_id, $menuItems, $staffIds, $tableIds);
        }

        $this->command->info('✅ Top-up complete!');
    }

    private function count(array $a): int { return count($a); }

    private function generateTopUpOrders(
        string $tenantId,
        string $branchId,
        array  $menuItems,
        array  $staffIds,
        array  $tableIds
    ): void {
        $orderRows  = [];
        $itemRows   = [];
        $payRows    = [];
        $histRows   = [];

        // Get current max order number for this branch to continue from there
        $maxNum = DB::table('orders')
            ->where('branch_id', $branchId)
            ->max(DB::raw('CAST(order_number AS UNSIGNED)'));
        $counter = ($maxNum ?? 0) + 1;

        // Generate 14 days of orders (days 14 → 0)
        for ($daysAgo = 14; $daysAgo >= 0; $daysAgo--) {
            $date       = $this->now->copy()->subDays($daysAgo)->startOfDay();
            $dailyCount = ($daysAgo === 0) ? rand(5, 12) : rand(12, 22);

            for ($o = 0; $o < $dailyCount; $o++) {
                $orderId     = (string) Str::uuid();
                $orderNumber = str_pad((string) $counter++, 5, '0', STR_PAD_LEFT);
                $orderTime   = $date->copy()->addMinutes(rand(600, 1320));

                $isDineIn = rand(0, 100) < 65;
                $isQr     = $isDineIn && rand(0, 100) < 35;
                $tableId  = ($isDineIn && !empty($tableIds)) ? $tableIds[array_rand($tableIds)] : null;
                $staffId  = !empty($staffIds) ? $staffIds[array_rand($staffIds)] : null;
                $source   = $isQr ? 'qr_customer' : 'pos';
                $status   = $this->pickStatus($daysAgo);

                $shuffled = $menuItems;
                shuffle($shuffled);
                $picked = [];
                foreach (array_slice($shuffled, 0, rand(2, 5)) as $mi) {
                    $qty = rand(1, 3);
                    $up  = (float) $mi['price'];
                    $picked[] = [
                        'id'           => (string) Str::uuid(),
                        'menu_item_id' => $mi['id'],
                        'name'         => $mi['name'],
                        'unit_price'   => $up,
                        'quantity'     => $qty,
                        'line_total'   => round($up * $qty, 2),
                    ];
                }

                $subtotal = round(array_sum(array_column($picked, 'line_total')), 2);
                $tax      = round($subtotal * 0.06, 2);
                $total    = round($subtotal + $tax, 2);

                $orderRows[] = [
                    'id'                  => $orderId,
                    'tenant_id'           => $tenantId,
                    'branch_id'           => $branchId,
                    'table_id'            => $tableId,
                    'session_id'          => null,
                    'created_by'          => $isQr ? null : $staffId,
                    'order_number'        => $orderNumber,
                    'type'                => $isDineIn ? 'dine_in' : 'takeout',
                    'status'              => $status,
                    'source'              => $source,
                    'subtotal'            => $subtotal,
                    'tax_amount'          => $tax,
                    'discount_amount'     => 0,
                    'total_amount'        => $total,
                    'note'                => null,
                    'idempotency_key'     => 'topup_' . $orderId,
                    'recalculated_at'     => $orderTime,
                    'kitchen_accepted_at' => in_array($status, ['preparing', 'ready', 'served']) ? $orderTime->copy()->addMinutes(2) : null,
                    'created_at'          => $orderTime,
                    'updated_at'          => $orderTime->copy()->addMinutes(rand(5, 45)),
                ];

                foreach ($picked as $oi) {
                    $itemRows[] = [
                        'id'           => $oi['id'],
                        'tenant_id'    => $tenantId,
                        'branch_id'    => $branchId,
                        'order_id'     => $orderId,
                        'menu_item_id' => $oi['menu_item_id'],
                        'name'         => $oi['name'],
                        'unit_price'   => $oi['unit_price'],
                        'quantity'     => $oi['quantity'],
                        'line_total'   => $oi['line_total'],
                        'note'         => null,
                        'status'       => $this->itemStatus($status),
                        'created_at'   => $orderTime,
                        'updated_at'   => $orderTime,
                    ];
                }

                if (in_array($status, ['served', 'ready'])) {
                    $paidAt = $orderTime->copy()->addMinutes(rand(10, 50));
                    $payRows[] = [
                        'id'                       => (string) Str::uuid(),
                        'tenant_id'                => $tenantId,
                        'branch_id'                => $branchId,
                        'order_id'                 => $orderId,
                        'customer_profile_id'      => null,
                        'method'                   => rand(0, 100) < 70 ? 'cash' : 'bank_transfer',
                        'status'                   => 'paid',
                        'amount'                   => $total,
                        'currency'                 => 'MYR',
                        'stripe_payment_intent_id' => null,
                        'stripe_charge_id'         => null,
                        'idempotency_key'           => 'tpay_' . $orderId,
                        'receipt_sent'             => 0,
                        'receipt_email'            => null,
                        'paid_at'                  => $paidAt,
                        'created_at'               => $orderTime,
                        'updated_at'               => $paidAt,
                    ];
                }

                $histRows[] = [
                    'id'          => (string) Str::uuid(),
                    'tenant_id'   => $tenantId,
                    'order_id'    => $orderId,
                    'from_status' => null,
                    'to_status'   => 'received',
                    'changed_by'  => $isQr ? null : $staffId,
                    'reason'      => null,
                    'created_at'  => $orderTime,
                ];
            }
        }

        $this->command->line("    Inserting " . count($orderRows) . " new orders...");
        foreach (array_chunk($orderRows, 200) as $c) DB::table('orders')->insert($c);
        foreach (array_chunk($itemRows, 500) as $c) DB::table('order_items')->insert($c);
        foreach (array_chunk($payRows, 200) as $c) DB::table('payments')->insert($c);
        foreach (array_chunk($histRows, 500) as $c) DB::table('order_status_history')->insert($c);

        // Rebuild daily summaries for last 14 days
        $this->rebuildDailySummaries($tenantId, $branchId);
    }

    private function rebuildDailySummaries(string $tenantId, string $branchId): void
    {
        for ($daysAgo = 14; $daysAgo >= 1; $daysAgo--) {
            $date = $this->now->copy()->subDays($daysAgo)->toDateString();

            // Delete existing summary for this date (we'll rebuild it with fresh totals)
            $existingId = DB::table('daily_summaries')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('summary_date', $date)
                ->value('id');

            if ($existingId) {
                DB::table('daily_summary_items')->where('summary_id', $existingId)->delete();
                DB::table('daily_summaries')->where('id', $existingId)->delete();
            }

            $orders = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->whereDate('created_at', $date)
                ->whereIn('status', ['served', 'ready'])
                ->select('id', 'total_amount', 'tax_amount')
                ->get();

            if ($orders->isEmpty()) continue;

            $summaryId  = (string) Str::uuid();
            $voids      = DB::table('orders')
                ->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                ->whereDate('created_at', $date)->where('status', 'voided')->count();
            $computedAt = $this->now->copy()->subDays($daysAgo - 1)->setTime(0, 5, 0);

            DB::table('daily_summaries')->insert([
                'id'                 => $summaryId,
                'tenant_id'          => $tenantId,
                'branch_id'          => $branchId,
                'summary_date'       => $date,
                'total_orders'       => $orders->count(),
                'total_revenue'      => round($orders->sum('total_amount'), 2),
                'total_tax'          => round($orders->sum('tax_amount'), 2),
                'total_refunds'      => 0.00,
                'total_voids'        => $voids,
                'total_transactions' => $orders->count(),
                'created_at'         => $computedAt,
                'updated_at'         => $computedAt,
            ]);

            $orderIds = $orders->pluck('id')->toArray();
            $topItems = DB::table('order_items')
                ->whereIn('order_id', $orderIds)
                ->select('menu_item_id', 'name', DB::raw('SUM(quantity) as qty_sold'), DB::raw('SUM(line_total) as revenue'))
                ->groupBy('menu_item_id', 'name')
                ->orderByDesc('qty_sold')->limit(5)->get();

            $summaryItemRows = [];
            foreach ($topItems as $ti) {
                $summaryItemRows[] = [
                    'id'            => (string) Str::uuid(),
                    'summary_id'    => $summaryId,
                    'menu_item_id'  => $ti->menu_item_id,
                    'item_name'     => $ti->name,
                    'quantity_sold' => (int) $ti->qty_sold,
                    'revenue'       => round((float) $ti->revenue, 2),
                    'created_at'    => $computedAt,
                ];
            }

            if (!empty($summaryItemRows)) {
                DB::table('daily_summary_items')->insert($summaryItemRows);
            }
        }
    }

    private function pickStatus(int $daysAgo): string
    {
        if ($daysAgo === 0) {
            $r = rand(0, 100);
            if ($r < 12) return 'received';
            if ($r < 30) return 'preparing';
            if ($r < 45) return 'ready';
            return 'served';
        }
        $r = rand(0, 100);
        if ($r < 88) return 'served';
        if ($r < 94) return 'canceled';
        return 'voided';
    }

    private function itemStatus(string $o): string
    {
        return match ($o) {
            'received'  => 'pending',
            'preparing' => 'preparing',
            'ready'     => 'ready',
            'served'    => 'served',
            default     => 'voided',
        };
    }
}
