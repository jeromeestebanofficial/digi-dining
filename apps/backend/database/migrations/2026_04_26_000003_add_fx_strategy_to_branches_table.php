<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            // per_transaction: rate captured fresh on every order
            // daily_snapshot: rate captured once per day; all orders that day use it
            $table->enum('exchange_rate_strategy', ['per_transaction', 'daily_snapshot'])
                  ->default('per_transaction')
                  ->after('currency');

            // Timestamp set when branch is first used. Once set, currency is immutable.
            $table->timestamp('currency_locked_at')->nullable()->after('exchange_rate_strategy');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['exchange_rate_strategy', 'currency_locked_at']);
        });
    }
};
