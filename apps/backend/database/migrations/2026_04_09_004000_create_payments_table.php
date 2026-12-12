<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->char('customer_profile_id', 36)->nullable()->comment('FK → customer_profiles.id — opt-in');
            $table->enum('method', ['stripe', 'cash', 'bank_transfer'])->comment('Payment method used');
            $table->enum('status', ['pending', 'paid', 'failed', 'refunded', 'partially_refunded'])->comment('Payment lifecycle status');
            $table->decimal('amount', 10, 2)->comment('Charged amount');
            $table->char('currency', 3)->comment('ISO currency code');
            $table->string('stripe_payment_intent_id', 255)->nullable()->comment('Stripe PI ID — null for cash');
            $table->string('stripe_charge_id', 255)->nullable()->comment('Stripe Charge ID after confirmation');
            $table->string('idempotency_key', 255)->comment('Dedup key — one per order attempt');
            $table->tinyInteger('receipt_sent')->comment('Receipt email delivered flag');
            $table->string('receipt_email', 255)->nullable()->comment('Delivery address for receipt');
            $table->timestamp('paid_at')->nullable()->comment('Confirmed payment timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('customer_profile_id')->references('id')->on('customer_profiles')->onDelete('set null');
            $table->index('order_id', 'idx_payments_order');
            $table->index(['tenant_id', 'branch_id'], 'idx_payments_tenant_branch');
            $table->unique('stripe_payment_intent_id', 'idx_payments_stripe_intent');
            $table->index(['branch_id', 'method', 'paid_at'], 'idx_payments_status');
            $table->unique('idempotency_key', 'idx_payments_idempotency');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
