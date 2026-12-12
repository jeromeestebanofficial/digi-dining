<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->date('best_before_date')->nullable()->after('last_restocked_at')->comment('FEFO expiry date');
            $table->date('prep_date')->nullable()->after('best_before_date')->comment('Date item was prepped');
            $table->string('batch_number', 100)->nullable()->after('prep_date')->comment('Batch or lot number');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn(['best_before_date', 'prep_date', 'batch_number']);
        });
    }
};
