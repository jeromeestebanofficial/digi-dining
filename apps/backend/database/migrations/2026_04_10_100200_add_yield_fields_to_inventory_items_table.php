<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->decimal('yield_percentage', 5, 2)->nullable()->after('batch_number')->comment('Usable fraction e.g. 70.00 = 70%');
            $table->decimal('portion_size', 10, 3)->nullable()->after('yield_percentage')->comment('Weight/count per serving');
            $table->string('portion_unit', 20)->nullable()->after('portion_size')->comment('Unit for portions e.g. g, pcs');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn(['yield_percentage', 'portion_size', 'portion_unit']);
        });
    }
};
