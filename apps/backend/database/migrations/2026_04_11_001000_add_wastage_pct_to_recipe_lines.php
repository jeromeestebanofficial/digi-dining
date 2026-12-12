<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipe_lines', function (Blueprint $table) {
            $table->decimal('wastage_pct', 5, 2)->nullable()->default(0)->after('unit');
        });
    }

    public function down(): void
    {
        Schema::table('recipe_lines', function (Blueprint $table) {
            $table->dropColumn('wastage_pct');
        });
    }
};
