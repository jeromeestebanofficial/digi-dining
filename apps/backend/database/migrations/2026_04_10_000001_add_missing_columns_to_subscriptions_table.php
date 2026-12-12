<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('grace_period_ends_at')->nullable()->after('canceled_at');
            $table->tinyInteger('cancel_at_period_end')->default(0)->after('grace_period_ends_at');
            $table->tinyInteger('manually_overridden')->default(0)->after('cancel_at_period_end');
            $table->text('override_note')->nullable()->after('manually_overridden');
        });

        // MySQL requires a raw ALTER to change ENUM values (SQLite uses string columns; skip).
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE subscriptions MODIFY COLUMN status ENUM('trialing','active','past_due','canceled','paused','incomplete') NOT NULL DEFAULT 'trialing'");
        }
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['grace_period_ends_at', 'cancel_at_period_end', 'manually_overridden', 'override_note']);
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE subscriptions MODIFY COLUMN status ENUM('trialing','active','past_due','canceled','incomplete') NOT NULL DEFAULT 'trialing'");
        }
    }
};
