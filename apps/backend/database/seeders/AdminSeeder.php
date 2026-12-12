<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\AdminRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email    = strtolower((string) env('PLATFORM_ADMIN_EMAIL'));
        $password = (string) env('PLATFORM_ADMIN_PASSWORD');
        $name     = (string) (env('PLATFORM_ADMIN_NAME') ?: 'DigiDining Super Admin');

        if ($email === '' && $password === '') {
            return;
        }

        if ($email === '' || $password === '') {
            throw new \RuntimeException('Set both PLATFORM_ADMIN_EMAIL and PLATFORM_ADMIN_PASSWORD to provision an administrator.');
        }

        if (! str_ends_with($email, '@digidining.com')) {
            throw new \RuntimeException('PLATFORM_ADMIN_EMAIL must use the @digidining.com domain.');
        }

        $admin = Admin::withTrashed()->updateOrCreate(
            ['email' => strtolower($email)],
            [
                'name'      => $name,
                'password'  => Hash::make($password),
                'is_active' => true,
                'deleted_at' => null,
            ],
        );

        $superAdminRole = AdminRole::where('slug', 'super-admin')->firstOrFail();
        $admin->roles()->syncWithoutDetaching([$superAdminRole->id]);
    }
}
