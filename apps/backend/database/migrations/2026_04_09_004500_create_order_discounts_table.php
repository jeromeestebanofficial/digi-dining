<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_discounts', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->char('discount_code_id', 36)->nullable()->comment('FK → discount_codes.id — null for manual');
            $table->enum('type', ['percentage', 'fixed', 'manual'])->comment('How discount was applied');
            $table->decimal('value', 10, 2)->comment('Rate or amount used');
            $table->decimal('amount_deducted', 10, 2)->comment('Actual amount removed from total');
            $table->unsignedBigInteger('applied_by')->nullable()->comment('FK → users.id — null for auto-applied');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('discount_code_id')->references('id')->on('discount_codes')->onDelete('set null');
            $table->foreign('applied_by')->references('id')->on('users')->onDelete('set null');
            $table->unique('order_id', 'idx_od_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_discounts');
    }
};
