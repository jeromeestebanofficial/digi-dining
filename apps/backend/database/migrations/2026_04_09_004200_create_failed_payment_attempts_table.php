<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('failed_payment_attempts', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->char('payment_id', 36)->nullable()->comment('FK → payments.id — null if PI creation failed');
            $table->string('stripe_error_code', 100)->nullable()->comment('Stripe API error code');
            $table->string('stripe_decline_code', 100)->nullable()->comment('Card decline reason code');
            $table->text('error_message')->nullable()->comment('Human-readable error detail');
            $table->decimal('amount', 10, 2)->comment('Amount that failed');
            $table->string('idempotency_key', 255)->comment('Key used in the failed attempt');
            $table->timestamp('created_at')->comment('Failure timestamp — append-only');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('payment_id')->references('id')->on('payments')->onDelete('set null');
            $table->index('order_id', 'idx_fpa_order');
            $table->index('tenant_id', 'idx_fpa_tenant');
            $table->index('created_at', 'idx_fpa_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('failed_payment_attempts');
    }
};
