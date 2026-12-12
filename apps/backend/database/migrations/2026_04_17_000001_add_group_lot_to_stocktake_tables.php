<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stocktake_sessions', function (Blueprint $table) {
            $table->char('group_id', 36)->nullable()->after('title');
            $table->index(['tenant_id', 'branch_id', 'group_id', 'status'], 'idx_stocktake_sessions_group');
        });

        Schema::table('stocktake_lines', function (Blueprint $table) {
            $table->char('inventory_lot_id', 36)->nullable()->after('inventory_item_id');

            $table->dropUnique('uq_stocktake_line_session_item');
            // New unique: (session, item, lot) — NULL lot_id = aggregate item-level line.
            // MySQL treats each NULL as distinct in unique indexes; the service layer
            // enforces uniqueness for item-level (NULL lot) lines via updateOrCreate.
            $table->unique(
                ['stocktake_session_id', 'inventory_item_id', 'inventory_lot_id'],
                'uq_stocktake_line_session_item_lot'
            );
        });
    }

    public function down(): void
    {
        Schema::table('stocktake_lines', function (Blueprint $table) {
            $table->dropUnique('uq_stocktake_line_session_item_lot');
            $table->unique(['stocktake_session_id', 'inventory_item_id'], 'uq_stocktake_line_session_item');
            $table->dropColumn('inventory_lot_id');
        });

        Schema::table('stocktake_sessions', function (Blueprint $table) {
            $table->dropIndex('idx_stocktake_sessions_group');
            $table->dropColumn('group_id');
        });
    }
};
