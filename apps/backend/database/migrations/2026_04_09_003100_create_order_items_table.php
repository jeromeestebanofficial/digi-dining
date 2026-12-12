<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->char('menu_item_id', 36)->comment('FK → menu_items.id — for reporting');
            $table->string('name', 255)->comment('Snapshot of item name at order time');
            $table->decimal('unit_price', 10, 2)->comment('Snapshot of price at order time');
            $table->unsignedTinyInteger('quantity')->comment('Number of units ordered');
            $table->decimal('line_total', 10, 2)->comment('unit_price × quantity — server enforced');
            $table->text('note')->nullable()->comment('Per-item customer note');
            $table->enum('status', ['pending', 'preparing', 'ready', 'served', 'voided'])->comment('KDS item-level status');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('menu_item_id')->references('id')->on('menu_items')->onDelete('restrict');
            $table->index('order_id', 'idx_oi_order');
            $table->index(['tenant_id', 'branch_id'], 'idx_oi_tenant_branch');
            $table->index('menu_item_id', 'idx_oi_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
