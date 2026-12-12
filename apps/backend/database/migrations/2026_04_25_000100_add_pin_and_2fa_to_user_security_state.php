<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_security_state', function (Blueprint $table) {
            $table->string('pin_hash', 255)->nullable()->after('session_timeout_minutes');
            $table->boolean('pin_must_change')->default(true)->after('pin_hash');
            $table->tinyInteger('pin_failed_attempts')->unsigned()->default(0)->after('pin_must_change');
            $table->timestamp('pin_locked_until')->nullable()->after('pin_failed_attempts');
            $table->string('totp_secret', 64)->nullable()->after('pin_locked_until');
            $table->boolean('totp_enabled')->default(false)->after('totp_secret');
            $table->timestamp('totp_enabled_at')->nullable()->after('totp_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('user_security_state', function (Blueprint $table) {
            $table->dropColumn([
                'pin_hash',
                'pin_must_change',
                'pin_failed_attempts',
                'pin_locked_until',
                'totp_secret',
                'totp_enabled',
                'totp_enabled_at',
            ]);
        });
    }
};
