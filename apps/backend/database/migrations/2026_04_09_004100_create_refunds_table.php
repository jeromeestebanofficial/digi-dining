<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('payment_id', 36)->comment('FK → payments.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->enum('initiator_type', ['user', 'admin'])->comment('Who initiated the refund');
            $table->char('initiator_id', 36)->comment('Polymorphic FK — user or admin ID');
            $table->string('stripe_refund_id', 255)->nullable()->comment('Stripe Refund object ID — null for cash');
            $table->decimal('amount', 10, 2)->comment('Refund amount');
            $table->string('reason', 255)->comment('Refund reason');
            $table->enum('status', ['pending', 'succeeded', 'failed'])->comment('Refund processing status');
            $table->text('notes')->nullable()->comment('Internal notes');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('payment_id')->references('id')->on('payments')->onDelete('restrict');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('restrict');
            $table->index('payment_id', 'idx_refunds_payment');
            $table->index(['tenant_id', 'branch_id'], 'idx_refunds_tenant_branch');
            $table->unique('stripe_refund_id', 'idx_refunds_stripe');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
