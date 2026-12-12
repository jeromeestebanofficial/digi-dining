<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stocktake_sessions', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->char('branch_id', 36);
            $table->char('user_id', 36);
            $table->string('status', 32);
            $table->string('mode', 16)->default('guided');
            $table->string('location_key', 160)->nullable();
            $table->string('title', 200)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->char('approved_by', 36)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->decimal('financial_impact_total', 14, 2)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'branch_id', 'status']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('stocktake_lines', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('stocktake_session_id', 36);
            $table->char('inventory_item_id', 36);
            $table->decimal('counted', 14, 3);
            $table->decimal('system_qty_snapshot', 14, 3)->nullable();
            $table->decimal('unit_cost_snapshot', 14, 4)->nullable();
            $table->decimal('value_variance', 14, 2)->nullable();
            $table->boolean('high_variance')->default(false);
            $table->string('batch_label', 120)->nullable();
            $table->timestamps();

            $table->unique(['stocktake_session_id', 'inventory_item_id'], 'uq_stocktake_line_session_item');
            $table->index('stocktake_session_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocktake_lines');
        Schema::dropIfExists('stocktake_sessions');
    }
};
