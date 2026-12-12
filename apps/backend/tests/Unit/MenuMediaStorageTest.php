<?php

use App\Support\MenuMediaStorage;
use Tests\TestCase;

uses(TestCase::class);

test('disk is s3 only when menu and default are both s3', function () {
    config(['filesystems.menu_upload_disk' => 's3', 'filesystems.default' => 's3']);
    expect(MenuMediaStorage::disk())->toBe('s3');
});

test('disk is public when default is not s3', function () {
    config(['filesystems.menu_upload_disk' => 's3', 'filesystems.default' => 'local']);
    expect(MenuMediaStorage::disk())->toBe('public');
});

test('disk is public when menu upload is not s3', function () {
    config(['filesystems.menu_upload_disk' => null, 'filesystems.default' => 's3']);
    expect(MenuMediaStorage::disk())->toBe('public');
});
