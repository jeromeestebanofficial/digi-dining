<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_inventory_snapshots', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->char('branch_id', 36);
            $table->char('inventory_item_id', 36);
            $table->date('snapshot_date');
            $table->decimal('closing_quantity', 10, 3);
            $table->decimal('closing_value', 12, 2)->default(0);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->cascadeOnDelete();
            $table->unique(['branch_id', 'inventory_item_id', 'snapshot_date'], 'uq_snapshot_item_date');
            $table->index(['tenant_id', 'branch_id', 'snapshot_date'], 'idx_snapshot_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_inventory_snapshots');
    }
};
