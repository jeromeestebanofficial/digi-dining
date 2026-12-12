<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->string('name', 255)->comment('Category display name');
            $table->text('description')->nullable()->comment('Optional description');
            $table->string('image_path', 500)->nullable()->comment('Object storage path');
            $table->smallInteger('sort_order')->comment('Display sort position');
            $table->tinyInteger('is_active')->comment('Category visible flag');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->index(['tenant_id', 'branch_id'], 'idx_mcat_tenant_branch');
            $table->index(['branch_id', 'is_active', 'deleted_at'], 'idx_mcat_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_categories');
    }
};
