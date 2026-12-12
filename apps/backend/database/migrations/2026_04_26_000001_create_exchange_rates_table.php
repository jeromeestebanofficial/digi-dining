<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            // Base and target ISO 4217 codes (e.g. SGD, PHP, USD)
            $table->char('base_currency', 3);
            $table->char('target_currency', 3);
            // The rate: 1 base = rate target
            $table->decimal('rate', 18, 8);
            // Which calendar day this rate represents (for daily-snapshot strategy)
            $table->date('rate_date');
            // Source: 'fxapi' | 'manual' | 'fallback'
            $table->string('source', 20)->default('fxapi');
            // Whether this is stale (API fetch failed, we carried forward last known)
            $table->boolean('is_stale')->default(false);
            $table->timestamps();

            // One authoritative rate per pair per day
            $table->unique(['base_currency', 'target_currency', 'rate_date']);
            $table->index(['base_currency', 'target_currency', 'rate_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
