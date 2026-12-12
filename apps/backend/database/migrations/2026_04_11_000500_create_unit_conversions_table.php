<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_conversions', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36)->nullable();
            $table->char('catalog_item_id', 36)->nullable();
            $table->string('from_unit', 30);
            $table->string('to_unit', 30);
            $table->decimal('factor', 15, 6);
            $table->boolean('is_global')->default(false);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('catalog_item_id')->references('id')->on('inventory_catalog')->cascadeOnDelete();
            $table->index(['tenant_id', 'from_unit', 'to_unit'], 'idx_uc_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_conversions');
    }
};
