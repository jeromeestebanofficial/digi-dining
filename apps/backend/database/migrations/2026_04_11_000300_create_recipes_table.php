<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->char('catalog_item_id', 36);
            $table->decimal('yield_qty', 10, 3)->default(1);
            $table->string('yield_unit', 30)->nullable();
            $table->text('instructions')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('catalog_item_id')->references('id')->on('inventory_catalog')->cascadeOnDelete();
            $table->unique(['tenant_id', 'catalog_item_id'], 'uq_recipe_catalog');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipes');
    }
};
