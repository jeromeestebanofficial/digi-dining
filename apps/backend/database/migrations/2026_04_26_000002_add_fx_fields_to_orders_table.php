<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Branch's own currency at order time (ISO 4217, e.g. PHP)
            $table->char('branch_currency', 3)->nullable()->after('total_amount');
            // Rate: 1 branch_currency = exchange_rate_to_base of base_currency
            $table->decimal('exchange_rate_to_base', 18, 8)->nullable()->after('branch_currency');
            // System base currency at order time (e.g. SGD)
            $table->char('base_currency', 3)->nullable()->after('exchange_rate_to_base');
            // total_amount converted to base currency (for cross-branch aggregation)
            $table->decimal('amount_base', 14, 4)->nullable()->after('base_currency');
            // Flag when rate was unavailable; amount_base was computed from last known rate
            $table->boolean('fx_rate_stale')->default(false)->after('amount_base');

            $table->index(['tenant_id', 'base_currency', 'created_at'], 'orders_tenant_base_currency_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_tenant_base_currency_idx');
            $table->dropColumn([
                'branch_currency',
                'exchange_rate_to_base',
                'base_currency',
                'amount_base',
                'fx_rate_stale',
            ]);
        });
    }
};
