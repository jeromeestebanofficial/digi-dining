<?php

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Branch;
use App\Models\Role;
use App\Models\SystemReport;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\AdminRolesSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

function platformFeedbackAdmin(): Admin
{
    $admin = Admin::create([
        'name'      => 'FB Admin',
        'email'     => 'fbadm-' . substr((string) Str::uuid(), 0, 8) . '@digidining.test',
        'password'  => Hash::make('Secret!234'),
        'is_active' => true,
    ]);

    $support = AdminRole::query()->where('slug', 'support')->first();
    if ($support) {
        $admin->roles()->syncWithoutDetaching([$support->id]);
    }

    return $admin;
}

test('platform feedback reports require admin guard', function () {
    config(['features.feedback_system' => true]);
    $this->getJson('/api/v1/platform/feedback-reports')->assertStatus(401);
});

test('platform feedback reports returns 404 when feature disabled', function () {
    $this->seed(AdminRolesSeeder::class);
    config(['features.feedback_system' => false]);
    Sanctum::actingAs(platformFeedbackAdmin(), ['*'], 'admin');
    $this->getJson('/api/v1/platform/feedback-reports')->assertNotFound();
});

test('platform can list feedback reports across tenants', function () {
    $this->seed(AdminRolesSeeder::class);
    $this->seed(PermissionSeeder::class);

    $suffix = substr((string) Str::uuid(), 0, 8);
    $tenant = Tenant::create([
        'name' => 'PFB '.$suffix,
        'slug' => 'pfb-'.$suffix,
        'subdomain' => 'pfb'.$suffix,
        'email' => 'pfb-'.$suffix.'@example.com',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    $roleStaff = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'staff',
        'display_name' => 'Staff',
        'is_system' => true,
    ]);

    $branch = Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'Main',
        'address' => '1 St',
        'city' => 'Singapore',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
        'is_active' => true,
    ]);

    (new SyncRolePermissionsSeeder)->run();

    $staff = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role_id' => $roleStaff->id,
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);

    $reportId = (string) Str::uuid();
    $row = new SystemReport([
        'tenant_id' => $tenant->id,
        'user_id' => $staff->id,
        'type' => SystemReport::TYPE_FEEDBACK,
        'description' => 'From test',
        'severity' => null,
        'metadata' => ['k' => 1],
        'status' => SystemReport::STATUS_NEW,
    ]);
    $row->id = $reportId;
    $row->save();

    config(['features.feedback_system' => true]);

    Sanctum::actingAs(platformFeedbackAdmin(), ['*'], 'admin');

    $res = $this->getJson('/api/v1/platform/feedback-reports');
    $res->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $reportId)
        ->assertJsonPath('data.0.tenant_id', $tenant->id);

    $show = $this->getJson('/api/v1/platform/feedback-reports/' . $reportId);
    $show->assertOk()->assertJsonPath('data.description', 'From test');

    $resolve = $this->patchJson('/api/v1/platform/feedback-reports/' . $reportId . '/resolve');
    $resolve->assertOk()->assertJsonPath('data.status', 'resolved');

    $markNew = $this->patchJson('/api/v1/platform/feedback-reports/' . $reportId . '/resolve', [
        'status' => 'new',
    ]);
    $markNew->assertOk()->assertJsonPath('data.status', 'new');
});
