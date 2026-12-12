<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stocktake_sessions', function (Blueprint $table): void {
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
        });

        Schema::table('stocktake_lines', function (Blueprint $table): void {
            $table->foreign('stocktake_session_id')->references('id')->on('stocktake_sessions')->cascadeOnDelete();
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stocktake_lines', function (Blueprint $table): void {
            $table->dropForeign(['stocktake_session_id']);
            $table->dropForeign(['inventory_item_id']);
        });

        Schema::table('stocktake_sessions', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id']);
            $table->dropForeign(['branch_id']);
        });
    }
};
