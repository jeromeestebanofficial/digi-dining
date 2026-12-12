<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('two_factor_recovery_codes', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->string('recoverable_type', 32);
            $table->string('recoverable_id', 36);
            $table->string('code_hash', 255);
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->index(['recoverable_type', 'recoverable_id'], 'idx_tfa_recovery_codes_owner');
            $table->index(['recoverable_type', 'recoverable_id', 'used_at'], 'idx_tfa_recovery_codes_unused');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_recovery_codes');
    }
};
