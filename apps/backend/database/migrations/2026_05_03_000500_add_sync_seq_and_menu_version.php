<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds `sync_seq` (monotonic microsecond counter) to all syncable tables so
 * the offline pull cursor can use a hybrid predicate:
 *   updated_at >= $since  OR  sync_seq > $lastSyncSeq
 *
 * The hybrid cursor closes the clock-skew gap: if a device's wall clock is
 * slightly behind the server's, rows written while it was offline are still
 * captured via the always-increasing sync_seq sequence.
 *
 * Also adds `menu_version UINT` to `branches` so the client can detect menu
 * changes and trigger a full menu re-bootstrap (Fix 4).
 */
return new class extends Migration
{
    private function indexExists(string $table, string $indexName): bool
    {
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();
        $prefixedTable = $connection->getTablePrefix().$table;

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return collect($connection->select('SHOW INDEX FROM `'.$prefixedTable.'`'))
                ->contains(fn ($row) => ($row->Key_name ?? null) === $indexName);
        }

        if ($driver === 'sqlite') {
            return collect($connection->select(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ?",
                [$prefixedTable, $indexName]
            ))->isNotEmpty();
        }

        if ($driver === 'pgsql') {
            return collect($connection->select(
                'SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
                [$prefixedTable, $indexName]
            ))->isNotEmpty();
        }

        return false;
    }

    private const SYNC_SEQ_TABLES = [
        'orders',
        'order_items',
        'payments',
        'table_sessions',
        'kds_bump_log',
        'menu_items',
        'menu_categories',
    ];

    public function up(): void
    {
        // ── sync_seq on syncable domain tables ────────────────────────────
        foreach (self::SYNC_SEQ_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (! Schema::hasColumn($table, 'sync_seq')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->unsignedBigInteger('sync_seq')
                        ->default(0)
                        ->comment('Monotonic microsecond counter set by HasSyncSeq on every write; used for hybrid pull cursor');
                });
            }

            // Dedicated index for the sync_seq > $last predicate.
            $indexName = "idx_{$table}_branch_sync_seq";
            if (! $this->indexExists($table, $indexName) && Schema::hasColumn($table, 'branch_id')) {
                Schema::table($table, function (Blueprint $t) use ($indexName) {
                    $t->index(['branch_id', 'sync_seq'], $indexName);
                });
            }
        }

        // ── menu_version on branches ──────────────────────────────────────
        if (Schema::hasTable('branches') && ! Schema::hasColumn('branches', 'menu_version')) {
            Schema::table('branches', function (Blueprint $t) {
                $t->unsignedInteger('menu_version')
                    ->default(0)
                    ->comment('Bumped whenever the branch menu changes; clients re-bootstrap the menu on mismatch');
            });
        }
    }

    public function down(): void
    {
        foreach (self::SYNC_SEQ_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $indexName = "idx_{$table}_branch_sync_seq";
            if ($this->indexExists($table, $indexName)) {
                Schema::table($table, function (Blueprint $t) use ($indexName) {
                    $t->dropIndex($indexName);
                });
            }
            if (Schema::hasColumn($table, 'sync_seq')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('sync_seq');
                });
            }
        }

        if (Schema::hasTable('branches') && Schema::hasColumn('branches', 'menu_version')) {
            Schema::table('branches', function (Blueprint $t) {
                $t->dropColumn('menu_version');
            });
        }
    }
};
