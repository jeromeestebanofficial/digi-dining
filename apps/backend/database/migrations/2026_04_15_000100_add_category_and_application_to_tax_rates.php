<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_rates', function (Blueprint $table) {
            // Which bucket the charge belongs to
            $table->enum('category', ['tax', 'fee'])
                ->default('tax')
                ->after('type')
                ->comment('tax = remitted to govt (GST/VAT); fee = retained by business (service charge)');

            // Which order types this rate applies to
            $table->enum('application', ['all', 'dine_in', 'takeaway', 'delivery'])
                ->default('all')
                ->after('category')
                ->comment('Order types that trigger this charge');
        });
    }

    public function down(): void
    {
        Schema::table('tax_rates', function (Blueprint $table) {
            $table->dropColumn(['category', 'application']);
        });
    }
};
