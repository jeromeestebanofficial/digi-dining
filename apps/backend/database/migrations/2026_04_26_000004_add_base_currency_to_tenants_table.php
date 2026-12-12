<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            // The authoritative system base currency for cross-branch aggregation.
            // Defaults to the tenant's existing currency field.
            // All orders store amount_base relative to this currency.
            $table->char('base_currency', 3)->nullable()->after('currency');
        });

        // Seed base_currency from existing currency for all tenants
        \DB::table('tenants')->update([
            'base_currency' => \DB::raw('currency'),
        ]);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('base_currency');
        });
    }
};
