<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('pinned_at')->nullable()->after('read_at');
            $table->index(['user_id', 'pinned_at'], 'idx_notif_user_pinned');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('idx_notif_user_pinned');
            $table->dropColumn('pinned_at');
        });
    }
};
