<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('two_factor_recovery_tokens', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->string('recoverable_type', 32);
            $table->string('recoverable_id', 36);
            $table->string('purpose', 32)->default('email_fallback');
            $table->string('token_hash', 255);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->string('requested_ip', 45)->nullable();
            $table->string('requested_user_agent', 1000)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['recoverable_type', 'recoverable_id'], 'idx_tfa_recovery_tokens_owner');
            $table->index(['purpose', 'expires_at'], 'idx_tfa_recovery_tokens_purpose_expiry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_recovery_tokens');
    }
};
