<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_item_modifier_groups', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('menu_item_id', 36)->comment('FK → menu_items.id');
            $table->char('modifier_group_id', 36)->comment('FK → modifier_groups.id');
            $table->smallInteger('sort_order')->comment('Display ordering per item');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('menu_item_id')->references('id')->on('menu_items')->onDelete('cascade');
            $table->foreign('modifier_group_id')->references('id')->on('modifier_groups')->onDelete('cascade');
            $table->unique(['menu_item_id', 'modifier_group_id'], 'idx_mimg_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_item_modifier_groups');
    }
};
