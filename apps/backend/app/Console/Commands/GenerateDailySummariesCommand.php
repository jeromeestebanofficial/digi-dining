<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GenerateDailySummariesCommand extends Command
{
    protected $signature = 'summaries:generate {--date= : Target date YYYY-MM-DD (defaults to yesterday)}';
    protected $description = 'Upsert daily_summaries for every branch for the given date';

    public function handle(): int
    {
        // Defaults to yesterday so the full day is complete before this runs at 03:00.
        $date = $this->option('date') ?? now()->subDay()->toDateString();

        $this->info("Generating daily summaries for {$date}…");

        $from = $date;
        $to   = $date . ' 23:59:59';

        $branches = DB::table('branches')->select('id AS branch_id', 'tenant_id')->get();

        $count = 0;

        foreach ($branches as $branch) {
            $orderRow = DB::table('orders')
                ->where('tenant_id', $branch->tenant_id)
                ->where('branch_id', $branch->branch_id)
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw("
                    COUNT(CASE WHEN status NOT IN ('canceled','voided') THEN 1 END)                    AS total_orders,
                    COALESCE(SUM(CASE WHEN status NOT IN ('canceled','voided') THEN total_amount END),0) AS total_revenue,
                    COALESCE(SUM(CASE WHEN status NOT IN ('canceled','voided') THEN tax_amount   END),0) AS total_tax,
                    COUNT(CASE WHEN status = 'voided' THEN 1 END)                                      AS total_voids
                ")
                ->first();

            $refundRow = DB::table('refunds')
                ->where('tenant_id', $branch->tenant_id)
                ->where('branch_id', $branch->branch_id)
                ->where('status', 'succeeded')
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw('COALESCE(SUM(amount),0) AS total_refunds')
                ->first();

            $txRow = DB::table('payments')
                ->where('tenant_id', $branch->tenant_id)
                ->where('branch_id', $branch->branch_id)
                ->whereIn('status', ['paid', 'refunded', 'partially_refunded'])
                ->whereBetween('paid_at', [$from, $to])
                ->selectRaw('COUNT(*) AS total_transactions')
                ->first();

            $now = now()->toDateTimeString();

            DB::table('daily_summaries')->upsert(
                [[
                    'id'                 => (string) Str::uuid(),
                    'tenant_id'          => $branch->tenant_id,
                    'branch_id'          => $branch->branch_id,
                    'summary_date'       => $date,
                    'total_orders'       => (int) ($orderRow?->total_orders ?? 0),
                    'total_revenue'      => round((float) ($orderRow?->total_revenue ?? 0), 2),
                    'total_tax'          => round((float) ($orderRow?->total_tax ?? 0), 2),
                    'total_refunds'      => round((float) ($refundRow?->total_refunds ?? 0), 2),
                    'total_voids'        => (int) ($orderRow?->total_voids ?? 0),
                    'total_transactions' => (int) ($txRow?->total_transactions ?? 0),
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ]],
                ['tenant_id', 'branch_id', 'summary_date'],
                ['total_orders', 'total_revenue', 'total_tax', 'total_refunds', 'total_voids', 'total_transactions', 'updated_at']
            );

            $count++;
        }

        $this->info("Done: {$count} branch summaries upserted.");

        return self::SUCCESS;
    }
}
