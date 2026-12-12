<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds optimistic-concurrency `version` column to menu_items and menu_categories.
 *
 * sync_seq was added in 2026_05_03_000500; this migration completes the
 * HasVersion trait requirement so SyncConcurrency::assertVersion() works for
 * menu mutations and the pull cursor can detect stale client copies.
 *
 * The companion (branch_id, sync_seq) index already exists from the earlier
 * migration; no index work is needed here.
 */
return new class extends Migration
{
    private const MENU_TABLES = ['menu_items', 'menu_categories'];

    public function up(): void
    {
        foreach (self::MENU_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (! Schema::hasColumn($table, 'version')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->unsignedBigInteger('version')
                        ->default(0)
                        ->comment('Optimistic concurrency token, server-incremented by HasVersion on mutation');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::MENU_TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'version')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('version');
                });
            }
        }
    }
};
