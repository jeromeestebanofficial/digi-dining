<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class PermissionSeeder extends Seeder
{
    /**
     * Seed all permissions from the Permission::MATRIX constant.
     * Idempotent — safe to run on every deploy.
     */
    public function run(): void
    {
        $now = now();

        foreach (Permission::MATRIX as $group => $permissions) {
            foreach ($permissions as $name => $description) {
                Permission::updateOrCreate(
                    ['name' => $name],
                    [
                        'group'       => $group,
                        'description' => $description,
                        'created_at'  => $now,
                    ]
                );
            }
        }
    }
}
