<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('table_id', 36)->nullable()->comment('FK → tables.id — null for takeout');
            $table->char('session_id', 36)->nullable()->comment('FK → table_sessions.id — null for POS');
            $table->unsignedBigInteger('created_by')->nullable()->comment('FK → users.id — null for QR orders');
            $table->string('order_number', 50)->comment('Human-readable branch-scoped number');
            $table->enum('type', ['dine_in', 'takeout'])->comment('Order type');
            $table->enum('status', ['received', 'preparing', 'ready', 'served', 'canceled', 'voided'])->comment('Current order status');
            $table->enum('source', ['pos', 'qr_customer', 'kiosk'])->comment('How order was placed');
            $table->decimal('subtotal', 10, 2)->comment('Pre-tax, pre-discount total');
            $table->decimal('tax_amount', 10, 2)->comment('Total tax applied — cached aggregate');
            $table->decimal('discount_amount', 10, 2)->comment('Total discount applied');
            $table->decimal('total_amount', 10, 2)->comment('Final charged amount — server computed');
            $table->text('note')->nullable()->comment('Order-level note');
            $table->string('idempotency_key', 255)->comment('Client-generated dedup key');
            $table->timestamp('recalculated_at')->nullable()->comment('Last server recalculation timestamp');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('table_id')->references('id')->on('tables')->onDelete('set null');
            $table->foreign('session_id')->references('id')->on('table_sessions')->onDelete('set null');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('set null');
            $table->index(['tenant_id', 'branch_id'], 'idx_orders_tenant_branch');
            $table->index(['branch_id', 'status'], 'idx_orders_status');
            $table->index('session_id', 'idx_orders_session');
            $table->unique(['branch_id', 'order_number'], 'idx_orders_number');
            $table->index(['branch_id', 'type', 'created_at'], 'idx_orders_created');
            $table->unique('idempotency_key', 'idx_orders_idempotency');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
