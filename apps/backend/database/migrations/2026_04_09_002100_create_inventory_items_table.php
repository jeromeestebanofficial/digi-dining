<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('menu_item_id', 36)->comment('FK → menu_items.id');
            $table->decimal('quantity', 10, 3)->comment('Current stock quantity');
            $table->string('unit', 20)->comment('Unit of measure e.g. pcs, kg');
            $table->decimal('low_stock_threshold', 10, 3)->nullable()->comment('Alert fires when quantity falls below');
            $table->decimal('reorder_point', 10, 3)->nullable()->comment('Suggested reorder level');
            $table->timestamp('last_restocked_at')->nullable()->comment('Last restock event timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('menu_item_id')->references('id')->on('menu_items')->onDelete('cascade');
            $table->unique(['branch_id', 'menu_item_id'], 'idx_inv_item');
            $table->index(['tenant_id', 'branch_id'], 'idx_inv_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_items');
    }
};
