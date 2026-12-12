<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->char('lot_id', 36)->nullable()->after('inventory_item_id');
            $table->foreign('lot_id')->references('id')->on('inventory_lots')->nullOnDelete();
            $table->index('lot_id', 'idx_sm_lot');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropForeign(['lot_id']);
            $table->dropIndex('idx_sm_lot');
            $table->dropColumn('lot_id');
        });
    }
};
