<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->char('catalog_item_id', 36)->nullable()->after('menu_item_id');
            $table->foreign('catalog_item_id')->references('id')->on('inventory_catalog')->nullOnDelete();
            $table->index('catalog_item_id', 'idx_inv_catalog_item');
        });

        // Make menu_item_id nullable so catalog-only items can exist
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->char('menu_item_id', 36)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropForeign(['catalog_item_id']);
            $table->dropIndex('idx_inv_catalog_item');
            $table->dropColumn('catalog_item_id');
        });
    }
};
