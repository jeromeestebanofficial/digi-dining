<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_alerts', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('inventory_item_id', 36)->comment('FK → inventory_items.id');
            $table->enum('type', ['low_stock', 'out_of_stock'])->comment('Alert category');
            $table->timestamp('notified_at')->nullable()->comment('Notification sent timestamp');
            $table->timestamp('resolved_at')->nullable()->comment('Stock restored timestamp');
            $table->timestamp('created_at')->comment('Alert fired timestamp');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->onDelete('cascade');
            $table->index('inventory_item_id', 'idx_sa_inv_item');
            $table->index(['tenant_id', 'branch_id'], 'idx_sa_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_alerts');
    }
};
