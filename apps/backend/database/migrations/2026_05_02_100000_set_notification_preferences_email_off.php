<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Product default: in-app notifications on, email channel off unless the user enables it.
     */
    public function up(): void
    {
        DB::table('notification_preferences')->update([
            'email' => 0,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Intentionally empty: we cannot know which users had email enabled before.
    }
};
