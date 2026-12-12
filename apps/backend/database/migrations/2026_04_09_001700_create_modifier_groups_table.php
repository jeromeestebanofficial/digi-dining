<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->string('name', 100)->comment('Group name e.g. Spice Level');
            $table->tinyInteger('is_required')->comment('Customer must make a selection');
            $table->unsignedTinyInteger('min_selections')->comment('Minimum selections required');
            $table->unsignedTinyInteger('max_selections')->comment('Maximum selections allowed');
            $table->smallInteger('sort_order')->comment('Display ordering');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->index(['tenant_id', 'branch_id'], 'idx_modgrp_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modifier_groups');
    }
};
