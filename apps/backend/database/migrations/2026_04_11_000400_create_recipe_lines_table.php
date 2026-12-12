<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('recipe_id', 36);
            $table->char('catalog_item_id', 36);
            $table->decimal('quantity', 10, 3);
            $table->string('unit', 30);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('recipe_id')->references('id')->on('recipes')->cascadeOnDelete();
            $table->foreign('catalog_item_id')->references('id')->on('inventory_catalog')->cascadeOnDelete();
            $table->index('recipe_id', 'idx_rl_recipe');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_lines');
    }
};
