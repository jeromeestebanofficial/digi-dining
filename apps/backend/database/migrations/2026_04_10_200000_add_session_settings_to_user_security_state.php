<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_security_state', function (Blueprint $table) {
            // Single-session enforcement: ID of the only valid Sanctum token.
            // Updated on every login; all other tokens are revoked.
            $table->unsignedBigInteger('active_token_id')->nullable()->after('last_failed_at');

            // Session inactivity timeout (per-user opt-in).
            $table->boolean('session_timeout_enabled')->default(false)->after('active_token_id');

            // How many idle minutes before the session expires (5–480 range enforced in middleware).
            $table->unsignedSmallInteger('session_timeout_minutes')->default(30)->after('session_timeout_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('user_security_state', function (Blueprint $table) {
            $table->dropColumn(['active_token_id', 'session_timeout_enabled', 'session_timeout_minutes']);
        });
    }
};
