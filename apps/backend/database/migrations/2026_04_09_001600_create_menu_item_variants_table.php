<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_item_variants', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('menu_item_id', 36)->comment('FK → menu_items.id');
            $table->string('name', 100)->comment('Variant label e.g. Large');
            $table->decimal('price', 10, 2)->comment('Variant-specific price');
            $table->string('sku', 100)->nullable()->comment('Variant-specific SKU');
            $table->tinyInteger('is_active')->comment('Variant available flag');
            $table->smallInteger('sort_order')->comment('Display ordering');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('menu_item_id')->references('id')->on('menu_items')->onDelete('cascade');
            $table->index('menu_item_id', 'idx_miv_item');
            $table->index(['tenant_id', 'branch_id'], 'idx_miv_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_item_variants');
    }
};
