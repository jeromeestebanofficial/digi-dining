<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('kitchen_accepted_at')
                ->nullable()
                ->after('recalculated_at')
                ->comment('Set when kitchen first accepts (e.g. status → preparing); blocks cancellation after');

            $table->index(['branch_id', 'status', 'created_at'], 'idx_orders_kds_queue');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('idx_orders_kds_queue');
            $table->dropColumn('kitchen_accepted_at');
        });
    }
};
