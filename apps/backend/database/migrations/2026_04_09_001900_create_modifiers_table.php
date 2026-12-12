<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modifiers', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('modifier_group_id', 36)->comment('FK → modifier_groups.id');
            $table->string('name', 100)->comment('Option label e.g. Extra Hot');
            $table->decimal('price_adjustment', 10, 2)->comment('Price delta — positive or negative');
            $table->tinyInteger('is_active')->comment('Option available flag');
            $table->smallInteger('sort_order')->comment('Display ordering');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('modifier_group_id')->references('id')->on('modifier_groups')->onDelete('cascade');
            $table->index('modifier_group_id', 'idx_modifiers_group');
            $table->index(['tenant_id', 'branch_id'], 'idx_modifiers_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modifiers');
    }
};
