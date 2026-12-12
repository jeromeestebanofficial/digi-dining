<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->string('stripe_payment_method_id', 255)->comment('Stripe PM object ID');
            $table->string('type', 50)->comment('e.g. card, bank_transfer');
            $table->string('brand', 50)->nullable()->comment('Card brand e.g. visa, mastercard');
            $table->char('last4', 4)->nullable()->comment('Last 4 digits — display only');
            $table->tinyInteger('exp_month')->nullable()->comment('Card expiry month');
            $table->smallInteger('exp_year')->nullable()->comment('Card expiry year');
            $table->tinyInteger('is_default')->comment('Default billing method flag');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->index('tenant_id', 'idx_pm_tenant');
            $table->index('stripe_payment_method_id', 'idx_pm_stripe');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
