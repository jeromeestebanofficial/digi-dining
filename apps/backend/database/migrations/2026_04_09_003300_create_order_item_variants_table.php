<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_item_variants', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('order_item_id', 36)->comment('FK → order_items.id');
            $table->char('variant_id', 36)->comment('FK → menu_item_variants.id');
            $table->string('name', 100)->comment('Snapshot of variant name');
            $table->decimal('price', 10, 2)->comment('Snapshot of variant price');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('order_item_id')->references('id')->on('order_items')->onDelete('cascade');
            $table->foreign('variant_id')->references('id')->on('menu_item_variants')->onDelete('restrict');
            $table->index('order_item_id', 'idx_oiv_order_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_item_variants');
    }
};
