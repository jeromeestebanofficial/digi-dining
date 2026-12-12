<?php

use App\Models\MenuCategory;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

test('menu category image_path is serialized as resolved url in array', function () {
    Storage::fake('public');
    config([
        'filesystems.menu_upload_disk' => null,
        'filesystems.default' => 'local',
        'app.url' => 'http://localhost:8000',
    ]);

    $cat = new MenuCategory([
        'tenant_id' => 't1',
        'branch_id' => 'b1',
        'name' => 'Test',
        'image_path' => 'tenants/t1/menu/x.jpg',
        'sort_order' => 0,
        'is_active' => true,
    ]);

    $arr = $cat->toArray();

    expect($arr['image_path'] ?? null)
        ->toBeString()
        ->toStartWith('http://');
});
