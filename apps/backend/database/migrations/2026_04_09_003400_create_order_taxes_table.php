<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_taxes', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->char('tax_rate_id', 36)->comment('FK → tax_rates.id');
            $table->string('name', 100)->comment('Snapshot of tax name');
            $table->decimal('rate', 5, 4)->comment('Snapshot of rate at order time');
            $table->decimal('amount', 10, 2)->comment('Calculated tax amount for this order');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('tax_rate_id')->references('id')->on('tax_rates')->onDelete('restrict');
            $table->index('order_id', 'idx_otax_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_taxes');
    }
};
