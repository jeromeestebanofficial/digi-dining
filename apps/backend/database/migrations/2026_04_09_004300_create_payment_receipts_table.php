<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_receipts', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('payment_id', 36)->comment('FK → payments.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->string('receipt_number', 100)->comment('Human-readable receipt number');
            $table->string('pdf_path', 500)->nullable()->comment('Object storage path to PDF');
            $table->string('emailed_to', 255)->nullable()->comment('Receipt delivery email');
            $table->timestamp('emailed_at')->nullable()->comment('Email sent timestamp');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('payment_id')->references('id')->on('payments')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->unique('payment_id', 'idx_receipts_payment');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_receipts');
    }
};
