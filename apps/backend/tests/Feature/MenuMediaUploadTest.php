<?php

use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\SyncRolePermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

function createTenantWithOwner(): User
{
    InventoryOrderTestContext::seedPermissions();

    $suffix = substr((string) Str::uuid(), 0, 8);

    $tenant = Tenant::create([
        'name' => 'Test Co',
        'slug' => 'test-co-'.$suffix,
        'subdomain' => 'testco'.$suffix,
        'email' => 'owner-'.$suffix.'@example.com',
        'country' => 'SG',
    ]);

    $role = Role::create([
        'tenant_id' => $tenant->id,
        'name' => 'owner',
        'display_name' => 'Owner',
        'is_system' => true,
    ]);

    Branch::create([
        'tenant_id' => $tenant->id,
        'name' => 'Main',
        'address' => '1 Test St',
        'city' => 'Singapore',
        'country' => 'SG',
        'timezone' => 'Asia/Singapore',
        'currency' => 'SGD',
    ]);

    InventoryOrderTestContext::ensureActiveSubscription($tenant);

    $user = User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => null,
        'role_id' => $role->id,
    ]);

    (new SyncRolePermissionsSeeder)->run();
    $user->clearPermissionCache();

    return $user;
}

it('uploads menu image to public disk and returns path and url', function () {
    Storage::fake('public');
    config([
        'filesystems.menu_upload_disk' => null,
        'filesystems.default' => 'local',
    ]);

    $user = createTenantWithOwner();
    Sanctum::actingAs($user);

    $file = UploadedFile::fake()->image('category.jpg', 120, 120);

    $response = $this->post('/api/v1/menu/upload-image', [
        'image' => $file,
    ]);

    $response->assertCreated();
    $data = $response->json();
    expect($data['path'])->toContain('tenants/'.$user->tenant_id.'/menu/')
        ->and($data['path'])->toEndWith('.jpg')
        ->and($data['url'])->toBeString()
        ->and($data['url'])->not->toBeEmpty();

    Storage::disk('public')->assertExists($data['path']);
});

it('uploads menu image to s3 when both MENU_UPLOAD_DISK and FILESYSTEM_DISK are s3', function () {
    Storage::fake('s3');
    config([
        'filesystems.menu_upload_disk' => 's3',
        'filesystems.default' => 's3',
    ]);

    $user = createTenantWithOwner();
    Sanctum::actingAs($user);

    $file = UploadedFile::fake()->image('cat.png', 80, 80);

    $response = $this->post('/api/v1/menu/upload-image', [
        'image' => $file,
    ]);

    $response->assertCreated();
    $path = $response->json('path');
    expect($path)->toEndWith('.png');
    Storage::disk('s3')->assertExists($path);
});

it('uses server public disk when only MENU_UPLOAD_DISK is s3', function () {
    Storage::fake('public');
    config([
        'filesystems.menu_upload_disk' => 's3',
        'filesystems.default' => 'local',
    ]);

    $user = createTenantWithOwner();
    Sanctum::actingAs($user);

    $file = UploadedFile::fake()->image('local.jpg', 60, 60);

    $response = $this->post('/api/v1/menu/upload-image', [
        'image' => $file,
    ]);

    $response->assertCreated();
    $path = $response->json('path');
    Storage::disk('public')->assertExists($path);
});
