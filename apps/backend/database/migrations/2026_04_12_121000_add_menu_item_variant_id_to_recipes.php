<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->char('menu_item_variant_id', 36)->nullable()->after('menu_item_id');
            $table->foreign('menu_item_variant_id')->references('id')->on('menu_item_variants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropForeign(['menu_item_variant_id']);
            $table->dropColumn('menu_item_variant_id');
        });
    }
};
