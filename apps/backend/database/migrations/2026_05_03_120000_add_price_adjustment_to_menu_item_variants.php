<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_item_variants', function (Blueprint $table) {
            $table->decimal('price_adjustment', 10, 2)
                ->default(0)
                ->after('price')
                ->comment('Added to menu item base_price; price column stays effective unit');
        });

        // Historical rows: adjustment = stored price minus parent item base price.
        // Correlated UPDATE (not MySQL-only UPDATE…JOIN) so SQLite / Postgres tests run cleanly.
        DB::statement(
            'UPDATE menu_item_variants
             SET price_adjustment = ROUND(price - (
                 SELECT base_price FROM menu_items WHERE menu_items.id = menu_item_variants.menu_item_id
             ), 2)'
        );
    }

    public function down(): void
    {
        Schema::table('menu_item_variants', function (Blueprint $table) {
            $table->dropColumn('price_adjustment');
        });
    }
};
