<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_items', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('category_id', 36)->comment('FK → menu_categories.id');
            $table->string('name', 255)->comment('Item display name');
            $table->text('description')->nullable()->comment('Item description');
            $table->decimal('base_price', 10, 2)->comment('Base price before modifiers/variants');
            $table->string('image_path', 500)->nullable()->comment('Object storage path');
            $table->string('sku', 100)->nullable()->comment('Internal stock-keeping unit');
            $table->tinyInteger('is_active')->comment('Item visible and orderable');
            $table->tinyInteger('is_out_of_stock')->comment('Blocks ordering immediately when true');
            $table->time('available_from')->nullable()->comment('Time-of-day availability start');
            $table->time('available_until')->nullable()->comment('Time-of-day availability end');
            $table->json('available_days')->nullable()->comment('Day-of-week availability array');
            $table->smallInteger('sort_order')->comment('Display sort position');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('category_id')->references('id')->on('menu_categories')->onDelete('restrict');
            $table->index(['tenant_id', 'branch_id'], 'idx_items_tenant_branch');
            $table->index('category_id', 'idx_items_category');
            $table->index(['branch_id', 'is_active', 'is_out_of_stock'], 'idx_items_active_oos');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_items');
    }
};
