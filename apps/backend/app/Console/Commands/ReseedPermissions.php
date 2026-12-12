<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Fixes tenants whose role_permissions were never seeded.
 *
 * This happens when PermissionSeeder was not run before the first
 * tenant registered — seedForTenant() found an empty permissions table
 * and exited early, leaving role_permissions empty for that tenant.
 *
 * Run once to repair all existing tenants, then never again.
 *
 * Usage:
 *   php artisan app:reseed-permissions             -- fix all tenants
 *   php artisan app:reseed-permissions --tenant=X  -- fix one tenant
 */
class ReseedPermissions extends Command
{
    protected $signature = 'app:reseed-permissions
                            {--tenant= : UUID of a specific tenant to fix (optional)}
                            {--force  : Skip confirmation prompt}';

    protected $description = 'Re-seed role_permissions for tenants that are missing them, and flush permission caches.';

    public function handle(RolePermissionService $service): int
    {
        // ── Step 1: Ensure the permissions table has data ────────────────
        $permCount = Permission::count();

        if ($permCount === 0) {
            $this->info('permissions table is empty — running PermissionSeeder first...');
            (new PermissionSeeder())->run();
            $permCount = Permission::count();
            $this->info("Seeded {$permCount} permissions.");
        } else {
            $this->info("permissions table: {$permCount} rows — OK");
        }

        // ── Step 2: Determine which tenants to fix ───────────────────────
        $tenantId = $this->option('tenant');

        $query = Tenant::query();
        if ($tenantId) {
            $query->where('id', $tenantId);
        }

        $tenants = $query->get(['id', 'name']);

        if ($tenants->isEmpty()) {
            $this->error('No tenants found.');
            return self::FAILURE;
        }

        $this->info("Found {$tenants->count()} tenant(s) to process.");

        if (! $this->option('force') && ! $this->confirm('Re-seed role_permissions for these tenants and flush their permission caches?', true)) {
            $this->info('Aborted.');
            return self::SUCCESS;
        }

        // ── Step 3: Re-seed each tenant ──────────────────────────────────
        $fixed = 0;
        $skipped = 0;

        foreach ($tenants as $tenant) {
            $this->line("  Processing tenant: {$tenant->name} ({$tenant->id})");

            // Remove stale role_permissions rows for this tenant so we can
            // re-insert cleanly (handles both empty AND partially seeded states).
            \Illuminate\Support\Facades\DB::table('role_permissions')
                ->where('tenant_id', $tenant->id)
                ->delete();

            try {
                $service->seedForTenant($tenant->id);
                $this->line("    <info>✓</info> role_permissions seeded.");
                $fixed++;
            } catch (\Throwable $e) {
                $this->line("    <error>✗</error> Failed: {$e->getMessage()}");
                $skipped++;
            }

            // ── Step 4: Flush permission caches for all users of this tenant ─
            $userIds = User::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->pluck('id');

            foreach ($userIds as $uid) {
                Cache::forget("user_permissions:{$uid}");
            }

            $this->line("    <info>✓</info> Flushed permission cache for {$userIds->count()} user(s).");
        }

        $this->newLine();
        $this->info("Done. Fixed: {$fixed} tenant(s). Skipped: {$skipped} tenant(s).");

        return self::SUCCESS;
    }
}
