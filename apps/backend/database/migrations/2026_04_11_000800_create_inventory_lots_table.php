<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_lots', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('inventory_item_id', 36);
            $table->string('batch_number', 100)->nullable();
            $table->decimal('quantity', 10, 3);
            $table->date('received_at');
            $table->date('best_before_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->cascadeOnDelete();
            $table->index(['inventory_item_id', 'is_active', 'best_before_date'], 'idx_lot_fefo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_lots');
    }
};
