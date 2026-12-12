<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('invoice_id', 36)->comment('FK → invoices.id');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->string('description', 255)->comment('Line item description');
            $table->integer('amount')->comment('Amount in minor units');
            $table->char('currency', 3)->comment('ISO currency code');
            $table->unsignedTinyInteger('quantity')->comment('Item quantity');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('invoice_id')->references('id')->on('invoices')->onDelete('cascade');
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->index('invoice_id', 'idx_invoice_items_invoice');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
    }
};
