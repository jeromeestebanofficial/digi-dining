<?php

use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InventoryOrderTestContext;

uses(RefreshDatabase::class);

it('creates menu item variants with price_adjustment and effective price', function () {
    $ctx = InventoryOrderTestContext::bootstrap();
    $cat = InventoryOrderTestContext::createMenuCategory($ctx['tenant'], $ctx['branch']);
    Sanctum::actingAs($ctx['user']);

    $res = $this->postJson('/api/v1/menu/items', [
        'category_id' => $cat->id,
        'name' => 'Flavored drink',
        'base_price' => 8.5,
        'variants' => [
            ['name' => 'Caramel', 'price_adjustment' => 0],
            ['name' => 'Mocha', 'price_adjustment' => 0.4],
        ],
    ]);

    $res->assertCreated();
    $variants = $res->json('data.variants');
    expect($variants)->toHaveCount(2);

    $mocha = collect($variants)->firstWhere('name', 'Mocha');
    expect($mocha)->not->toBeNull();
    expect((float) $mocha['price_adjustment'])->toBe(0.4);
    expect((float) $mocha['price'])->toBe(8.9);

    $caramel = collect($variants)->firstWhere('name', 'Caramel');
    expect((float) $caramel['price_adjustment'])->toBe(0.0);
    expect((float) $caramel['price'])->toBe(8.5);
});

it('recomputes variant effective price when base_price changes', function () {
    $ctx = InventoryOrderTestContext::bootstrap();
    $cat = InventoryOrderTestContext::createMenuCategory($ctx['tenant'], $ctx['branch']);
    Sanctum::actingAs($ctx['user']);

    $create = $this->postJson('/api/v1/menu/items', [
        'category_id' => $cat->id,
        'name' => 'Sized meal',
        'base_price' => 10,
        'variants' => [
            ['name' => 'Regular', 'price_adjustment' => 0],
            ['name' => 'Large', 'price_adjustment' => 2],
        ],
    ]);
    $create->assertCreated();
    $itemId = $create->json('data.id');

    $patch = $this->putJson("/api/v1/menu/items/{$itemId}", [
        'base_price' => 12,
    ]);
    $patch->assertOk();

    $item = MenuItem::with('variants')->findOrFail($itemId);
    $large = $item->variants->firstWhere('name', 'Large');
    expect($large)->not->toBeNull();
    expect((float) $large->price_adjustment)->toBe(2.0);
    expect((float) $large->price)->toBe(14.0);
});
