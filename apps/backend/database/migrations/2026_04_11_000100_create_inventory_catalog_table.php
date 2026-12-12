<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_catalog', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36)->nullable();
            $table->string('name', 255);
            $table->string('sku', 100)->nullable();
            $table->string('image_path', 500)->nullable();
            $table->enum('item_type', ['raw_ingredient', 'wip', 'finished_good', 'supplies']);
            $table->string('category', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('purchase_unit', 30)->nullable();
            $table->string('usage_unit', 30)->nullable();
            $table->decimal('cost_per_purchase_unit', 12, 4)->nullable();
            $table->boolean('is_global')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'item_type'], 'idx_catalog_tenant_type');
            $table->index('is_global', 'idx_catalog_global');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_catalog');
    }
};
