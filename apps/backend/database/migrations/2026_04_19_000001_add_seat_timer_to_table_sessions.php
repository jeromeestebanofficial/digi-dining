<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->timestamp('seat_timer_started_at')->nullable()->after('expires_at');
            $table->timestamp('seat_timer_deadline_at')->nullable()->after('seat_timer_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropColumn(['seat_timer_started_at', 'seat_timer_deadline_at']);
        });
    }
};
