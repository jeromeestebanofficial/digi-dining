<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->string('totp_secret', 64)->nullable()->after('locked_until');
            $table->boolean('totp_enabled')->default(false)->after('totp_secret');
            $table->timestamp('totp_enabled_at')->nullable()->after('totp_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->dropColumn(['totp_secret', 'totp_enabled', 'totp_enabled_at']);
        });
    }
};
