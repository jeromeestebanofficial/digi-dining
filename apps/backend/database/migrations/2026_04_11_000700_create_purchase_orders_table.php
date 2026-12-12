<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->char('branch_id', 36);
            $table->char('supplier_id', 36)->nullable();
            $table->enum('status', ['draft', 'submitted', 'partial', 'received', 'cancelled'])->default('draft');
            $table->date('order_date')->nullable();
            $table->date('expected_date')->nullable();
            $table->date('received_date')->nullable();
            $table->text('notes')->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('supplier_id')->references('id')->on('suppliers')->nullOnDelete();
            $table->index(['tenant_id', 'branch_id', 'status'], 'idx_po_tenant_branch_status');
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('purchase_order_id', 36);
            $table->char('catalog_item_id', 36);
            $table->decimal('quantity', 10, 3);
            $table->string('unit', 30);
            $table->decimal('unit_cost', 12, 4)->default(0);
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->decimal('received_qty', 10, 3)->default(0);
            $table->timestamps();

            $table->foreign('purchase_order_id')->references('id')->on('purchase_orders')->cascadeOnDelete();
            $table->foreign('catalog_item_id')->references('id')->on('inventory_catalog')->cascadeOnDelete();
            $table->index('purchase_order_id', 'idx_pol_po');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
    }
};
