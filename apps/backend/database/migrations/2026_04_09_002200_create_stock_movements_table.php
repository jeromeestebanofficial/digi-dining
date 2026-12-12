<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('inventory_item_id', 36)->comment('FK → inventory_items.id');
            $table->enum('type', ['restock', 'sale', 'void', 'manual_adjustment', 'waste'])->comment('Movement type');
            $table->decimal('quantity_change', 10, 3)->comment('Delta — positive = in, negative = out');
            $table->decimal('quantity_after', 10, 3)->comment('Snapshot of quantity after movement');
            $table->enum('actor_type', ['user', 'system', 'admin'])->comment('Who triggered the movement');
            $table->char('actor_id', 36)->nullable()->comment('FK → users.id — null when actor_type = system');
            $table->string('reference_type', 50)->nullable()->comment('Polymorphic — e.g. orders, refunds');
            $table->char('reference_id', 36)->nullable()->comment('Polymorphic reference ID');
            $table->text('note')->nullable()->comment('Optional context note');
            $table->timestamp('created_at')->comment('Movement timestamp — append-only');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->onDelete('cascade');
            $table->index(['inventory_item_id', 'created_at'], 'idx_stockmov_inv_item');
            $table->index(['tenant_id', 'branch_id'], 'idx_stockmov_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
