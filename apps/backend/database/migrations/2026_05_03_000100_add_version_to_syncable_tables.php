<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds optimistic-concurrency `version` column to all syncable domain tables,
 * and brings `kds_bump_log` and `pin_reset_requests` up to standard timestamp
 * coverage (`updated_at`) so the offline pull cursor can rely on a uniform
 * `updated_at > since OR version > last_version` predicate.
 *
 * Server is the only writer of `version`. Clients echo it as `expected_version`
 * (or `If-Match`) on mutations and receive a 409 + canonical entity on mismatch.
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

    private const VERSION_TABLES = [
        'orders',
        'order_items',
        'payments',
        'table_sessions',
        'kds_bump_log',
        'pin_reset_requests',
    ];

    public function up(): void
    {
        foreach (self::VERSION_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (! Schema::hasColumn($table, 'version')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->unsignedBigInteger('version')->default(0)->comment('Optimistic concurrency token, server-incremented on mutation');
                });
            }
        }

        // kds_bump_log was created with `bumped_at` only — add `updated_at` so the sync
        // pull cursor can include it. `created_at` is left as-is (rows are immutable bumps).
        if (Schema::hasTable('kds_bump_log') && ! Schema::hasColumn('kds_bump_log', 'updated_at')) {
            Schema::table('kds_bump_log', function (Blueprint $t) {
                $t->timestamp('updated_at')->nullable()->after('bumped_at');
            });
        }

        // pin_reset_requests was created with `created_at` only — add `updated_at`.
        if (Schema::hasTable('pin_reset_requests') && ! Schema::hasColumn('pin_reset_requests', 'updated_at')) {
            Schema::table('pin_reset_requests', function (Blueprint $t) {
                $t->timestamp('updated_at')->nullable()->after('resolved_at');
            });
        }

        // Composite index used by /v1/sync/pull to scan deltas efficiently.
        // (branch_id, updated_at) lets the cursor query stay sargable even on hot tables.
        foreach (self::VERSION_TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'updated_at') || ! Schema::hasColumn($table, 'branch_id')) {
                continue;
            }
            $indexName = "idx_{$table}_branch_updated";
            if (! $this->indexExists($table, $indexName)) {
                Schema::table($table, function (Blueprint $t) use ($indexName) {
                    $t->index(['branch_id', 'updated_at'], $indexName);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::VERSION_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $indexName = "idx_{$table}_branch_updated";
            if ($this->indexExists($table, $indexName)) {
                Schema::table($table, function (Blueprint $t) use ($indexName) {
                    $t->dropIndex($indexName);
                });
            }
            if (Schema::hasColumn($table, 'version')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('version');
                });
            }
        }

        if (Schema::hasTable('pin_reset_requests') && Schema::hasColumn('pin_reset_requests', 'updated_at')) {
            Schema::table('pin_reset_requests', function (Blueprint $t) {
                $t->dropColumn('updated_at');
            });
        }
        if (Schema::hasTable('kds_bump_log') && Schema::hasColumn('kds_bump_log', 'updated_at')) {
            Schema::table('kds_bump_log', function (Blueprint $t) {
                $t->dropColumn('updated_at');
            });
        }
    }
};
