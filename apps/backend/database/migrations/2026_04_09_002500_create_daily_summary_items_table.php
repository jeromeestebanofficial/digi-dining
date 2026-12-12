<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_summary_items', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('summary_id', 36)->comment('FK → daily_summaries.id');
            $table->char('menu_item_id', 36)->comment('FK → menu_items.id');
            $table->string('item_name', 255)->comment('Snapshot of item name at summary time');
            $table->unsignedInteger('quantity_sold')->comment('Units sold that day');
            $table->decimal('revenue', 10, 2)->comment('Revenue from this item that day');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('summary_id')->references('id')->on('daily_summaries')->onDelete('cascade');
            $table->foreign('menu_item_id')->references('id')->on('menu_items')->onDelete('restrict');
            $table->index('summary_id', 'idx_dsi_summary');
            $table->index('menu_item_id', 'idx_dsi_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_summary_items');
    }
};
