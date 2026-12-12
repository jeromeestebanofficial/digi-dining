<?php

use App\Support\MenuImageUrl;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

test('resolve returns https urls unchanged', function () {
    expect(MenuImageUrl::resolve('https://bucket.s3.amazonaws.com/a/b.jpg'))
        ->toBe('https://bucket.s3.amazonaws.com/a/b.jpg');
});

test('resolve maps storage path to public disk url', function () {
    Storage::fake('public');
    config([
        'filesystems.menu_upload_disk' => null,
        'filesystems.default' => 'local',
    ]);

    $url = MenuImageUrl::resolve('tenants/t1/menu/x.jpg');

    expect($url)->toBeString()->toContain('tenants/t1/menu/x.jpg');
});

test('normalizeToStorageKey accepts raw tenant path', function () {
    expect(MenuImageUrl::normalizeToStorageKey('t1', 'tenants/t1/menu/x.jpg'))
        ->toBe('tenants/t1/menu/x.jpg');
});

test('normalizeToStorageKey rejects other tenant prefix', function () {
    expect(MenuImageUrl::normalizeToStorageKey('t1', 'tenants/t2/menu/x.jpg'))->toBeNull();
});

test('normalizeToStorageKey parses S3 virtual-hosted url', function () {
    config(['filesystems.disks.s3.bucket' => 'mybucket']);

    $url = 'https://mybucket.s3.amazonaws.com/tenants/t1/menu/a.jpg';

    expect(MenuImageUrl::normalizeToStorageKey('t1', $url))->toBe('tenants/t1/menu/a.jpg');
});

test('normalizeToStorageKey parses app storage url', function () {
    expect(MenuImageUrl::normalizeToStorageKey('t1', '/storage/tenants/t1/menu/a.jpg'))
        ->toBe('tenants/t1/menu/a.jpg');
});
