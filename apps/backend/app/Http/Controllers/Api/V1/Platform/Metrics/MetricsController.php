<?php

namespace App\Http\Controllers\Api\V1\Platform\Metrics;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MetricsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from'     => ['nullable', 'date'],
            'to'       => ['nullable', 'date'],
            'interval' => ['nullable', 'in:day,week'],
        ]);

        $from     = $validated['from']     ?? now()->subDays(30)->toDateString();
        $to       = $validated['to']       ?? now()->toDateString();
        $interval = $validated['interval'] ?? 'day';

        return response()->json([
            'tenants'       => $this->tenantMetrics($from, $to),
            'subscriptions' => $this->subscriptionMetrics(),
            'revenue'       => $this->revenueMetrics($from, $to, $interval),
            'transactions'  => $this->transactionMetrics($from, $to, $interval),
            'users'         => $this->userMetrics($from, $to, $interval),
            'range'         => compact('from', 'to', 'interval'),
        ]);
    }

    private function tenantMetrics(string $from, string $to): array
    {
        $total    = DB::table('tenants')->whereNull('deleted_at')->count();
        $active   = DB::table('tenants')->whereNull('deleted_at')->where('is_active', true)->count();
        $inactive = $total - $active;

        $signups = DB::table('tenants')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->count();

        $prevFrom = now()->parse($from)->subDays(
            now()->parse($to)->diffInDays(now()->parse($from)) + 1
        )->toDateString();

        $prevSignups = DB::table('tenants')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$prevFrom . ' 00:00:00', $from . ' 00:00:00'])
            ->count();

        $growthRate = $prevSignups > 0
            ? round((($signups - $prevSignups) / $prevSignups) * 100, 1)
            : ($signups > 0 ? 100.0 : 0.0);

        $signupsByDay = DB::table('tenants')
            ->selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->groupByRaw('DATE(created_at)')
            ->orderBy('date')
            ->get();

        return [
            'total'          => $total,
            'active'         => $active,
            'inactive'       => $inactive,
            'signups_range'  => $signups,
            'signups_by_day' => $signupsByDay,
            'growth_rate'    => $growthRate,
        ];
    }

    private function subscriptionMetrics(): array
    {
        $latestIds = DB::table('subscriptions as s1')
            ->selectRaw('MAX(s1.id) as id')
            ->whereNull('s1.deleted_at')
            ->groupBy('s1.tenant_id');

        $breakdown = DB::table('subscriptions')
            ->selectRaw('status, COUNT(*) as count')
            ->joinSub($latestIds, 'latest', fn ($join) => $join->on('subscriptions.id', '=', 'latest.id'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $byPlan = DB::table('subscriptions')
            ->select('plans.name as plan', DB::raw('COUNT(*) as count'))
            ->joinSub($latestIds, 'latest', fn ($join) => $join->on('subscriptions.id', '=', 'latest.id'))
            ->join('plans', 'subscriptions.plan_id', '=', 'plans.id')
            ->groupBy('plans.name')
            ->pluck('count', 'plan');

        return [
            'by_status' => $breakdown,
            'by_plan'   => $byPlan,
        ];
    }

    private function revenueMetrics(string $from, string $to, string $interval): array
    {
        $hasInvoices = DB::table('invoices')->exists();

        if (! $hasInvoices) {
            return [
                'source'    => 'none',
                'note'      => 'No invoice data in DB. Integrate Stripe reporting for accurate revenue.',
                'mrr'       => 0,
                'total_rev' => 0,
                'timeseries' => [],
                'avg_order_value' => 0,
            ];
        }

        $mrr = DB::table('invoices')
            ->where('status', 'paid')
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('amount_total');

        $total = DB::table('invoices')
            ->where('status', 'paid')
            ->sum('amount_total');

        $totalInRange = DB::table('invoices')
            ->where('status', 'paid')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->count();

        $avgOrderValue = $totalInRange > 0
            ? round(DB::table('invoices')
                ->where('status', 'paid')
                ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
                ->avg('amount_total') ?? 0, 2)
            : 0;

        $timeseries = $this->buildTimeseries(
            'invoices',
            'amount_total',
            $from,
            $to,
            $interval,
        );

        return [
            'source'          => 'invoices_table',
            'mrr'             => (float) $mrr,
            'total_rev'       => (float) $total,
            'avg_order_value' => $avgOrderValue,
            'timeseries'      => $timeseries,
        ];
    }

    private function transactionMetrics(string $from, string $to, string $interval): array
    {
        $ordersTableExists = \Illuminate\Support\Facades\Schema::hasTable('orders');

        if (! $ordersTableExists) {
            return ['total' => 0, 'timeseries' => []];
        }

        $total = DB::table('orders')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->count();

        $timeseries = $this->buildCountTimeseries('orders', $from, $to, $interval);

        $avgOrderValue = $total > 0
            ? round(
                (float) DB::table('orders')
                    ->whereNull('deleted_at')
                    ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
                    ->avg('total_amount') ?? 0,
                2
            )
            : 0;

        return [
            'total'           => $total,
            'avg_order_value' => $avgOrderValue,
            'timeseries'      => $timeseries,
        ];
    }

    private function userMetrics(string $from, string $to, string $interval): array
    {
        $usersTableExists = \Illuminate\Support\Facades\Schema::hasTable('users');

        if (! $usersTableExists) {
            return ['total' => 0, 'active' => 0, 'new_in_range' => 0, 'timeseries' => []];
        }

        $total  = DB::table('users')->whereNull('deleted_at')->count();
        $active = DB::table('users')
            ->whereNull('deleted_at')
            ->where('last_login_at', '>=', now()->subDays(30))
            ->count();

        $newInRange = DB::table('users')
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->count();

        $timeseries = $this->buildCountTimeseries('users', $from, $to, $interval);

        return [
            'total'        => $total,
            'active'       => $active,
            'new_in_range' => $newInRange,
            'timeseries'   => $timeseries,
        ];
    }

    private function buildTimeseries(
        string $table,
        string $sumColumn,
        string $from,
        string $to,
        string $interval,
    ): array {
        $dateExpr = $this->dateBucketExpr($interval);

        return DB::table($table)
            ->selectRaw("{$dateExpr} as date, SUM({$sumColumn}) as value")
            ->where('status', 'paid')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->groupByRaw($dateExpr)
            ->orderBy('date')
            ->get()
            ->toArray();
    }

    private function buildCountTimeseries(
        string $table,
        string $from,
        string $to,
        string $interval,
    ): array {
        $dateExpr = $this->dateBucketExpr($interval);

        return DB::table($table)
            ->selectRaw("{$dateExpr} as date, COUNT(*) as value")
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->groupByRaw($dateExpr)
            ->orderBy('date')
            ->get()
            ->toArray();
    }

    private function dateBucketExpr(string $interval): string
    {
        if ($interval !== 'week') {
            return 'DATE(created_at)';
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            return "DATE(created_at, '-' || ((CAST(strftime('%w', created_at) AS integer) + 6) % 7) || ' days')";
        }

        return 'DATE(DATE_SUB(created_at, INTERVAL WEEKDAY(created_at) DAY))';
    }
}
