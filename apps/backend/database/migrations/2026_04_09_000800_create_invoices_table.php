<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('subscription_id', 36)->comment('FK → subscriptions.id');
            $table->string('stripe_invoice_id', 255)->comment('Stripe Invoice object ID');
            $table->integer('amount_due')->comment('Amount due in minor units (cents)');
            $table->integer('amount_paid')->comment('Amount paid in minor units');
            $table->char('currency', 3)->comment('ISO currency code');
            $table->enum('status', ['draft', 'open', 'paid', 'void', 'uncollectible'])->comment('Invoice lifecycle status');
            $table->string('invoice_pdf_url', 500)->nullable()->comment('Stripe-hosted PDF URL');
            $table->timestamp('period_start')->comment('Billing period start');
            $table->timestamp('period_end')->comment('Billing period end');
            $table->timestamp('paid_at')->nullable()->comment('Payment confirmed timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->onDelete('cascade');
            $table->unique('stripe_invoice_id', 'idx_invoices_stripe');
            $table->index('tenant_id', 'idx_invoices_tenant');
            $table->index('status', 'idx_invoices_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
