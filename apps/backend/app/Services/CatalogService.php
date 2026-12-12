<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\UnitConversion;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class CatalogService
{
    /**
     * Align with frontend `canonicalUnitSymbol`: mL, L, etc.
     */
    private function normalizeUnitSymbol(string $symbol): string
    {
        $s = trim($symbol);
        if ($s === '') {
            return $s;
        }
        // Milliliter: ml, mL, ML, Ml → canonical mL (matches frontend / UnitService)
        if (strlen($s) === 2 && strcasecmp($s, 'ml') === 0) {
            return 'mL';
        }
        if (strlen($s) === 1 && strcasecmp($s, 'l') === 0) {
            return 'L';
        }

        return $s;
    }

    public function list(User $actor, ?string $type = null, ?string $search = null, int $perPage = 25): LengthAwarePaginator
    {
        $query = CatalogItem::query()
            ->where(function ($q) use ($actor) {
                $q->where('tenant_id', $actor->tenant_id)
                  ->orWhere('is_global', true);
            });

        if ($type) {
            $query->where('item_type', $type);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%")
                  ->orWhere('category', 'like', "%{$search}%")
                  ->orWhere('storage_location', 'like', "%{$search}%");
            });
        }

        return $query->orderBy('name')->paginate($perPage);
    }

    public function show(string $id): CatalogItem
    {
        return CatalogItem::with(['recipe.lines.catalogItem', 'unitConversions'])->findOrFail($id);
    }

    public function create(User $actor, array $data): CatalogItem
    {
        $pu = $data['purchase_unit'] ?? null;
        $uu = $data['usage_unit'] ?? null;

        return CatalogItem::create([
            'tenant_id'              => $data['is_global'] ?? false ? null : $actor->tenant_id,
            'supplier_id'            => $data['supplier_id'] ?? null,
            'name'                   => $data['name'],
            'sku'                    => $data['sku'] ?? null,
            'image_path'             => $data['image_path'] ?? null,
            'item_type'              => $data['item_type'],
            'category'               => $data['category'] ?? null,
            'description'            => $data['description'] ?? null,
            'storage_location'       => $data['storage_location'] ?? null,
            'purchase_unit'          => $pu !== null && $pu !== '' ? $this->normalizeUnitSymbol((string) $pu) : null,
            'usage_unit'             => $uu !== null && $uu !== '' ? $this->normalizeUnitSymbol((string) $uu) : null,
            'cost_per_purchase_unit' => $data['cost_per_purchase_unit'] ?? null,
            'is_global'              => $data['is_global'] ?? false,
        ]);
    }

    public function update(string $id, array $data): CatalogItem
    {
        $item = CatalogItem::findOrFail($id);
        if (array_key_exists('purchase_unit', $data) && $data['purchase_unit'] !== null && $data['purchase_unit'] !== '') {
            $data['purchase_unit'] = $this->normalizeUnitSymbol((string) $data['purchase_unit']);
        }
        if (array_key_exists('usage_unit', $data) && $data['usage_unit'] !== null && $data['usage_unit'] !== '') {
            $data['usage_unit'] = $this->normalizeUnitSymbol((string) $data['usage_unit']);
        }
        $item->update($data);
        return $item->fresh();
    }

    public function delete(string $id): void
    {
        CatalogItem::findOrFail($id)->delete();
    }

    /* ── UOM Conversions ── */

    public function listConversions(?string $tenantId = null, ?string $catalogItemId = null): Collection
    {
        return UnitConversion::query()
            ->where(function ($q) use ($tenantId) {
                $q->where('tenant_id', $tenantId)->orWhere('is_global', true);
            })
            ->when($catalogItemId, fn ($q) => $q->where('catalog_item_id', $catalogItemId))
            ->get();
    }

    public function createConversion(User $actor, array $data): UnitConversion
    {
        return UnitConversion::create([
            'tenant_id'       => $data['is_global'] ?? false ? null : $actor->tenant_id,
            'catalog_item_id' => $data['catalog_item_id'] ?? null,
            'from_unit'       => $this->normalizeUnitSymbol((string) $data['from_unit']),
            'to_unit'         => $this->normalizeUnitSymbol((string) $data['to_unit']),
            'factor'          => $data['factor'],
            'is_global'       => $data['is_global'] ?? false,
        ]);
    }

    public function deleteConversion(string $id): void
    {
        UnitConversion::findOrFail($id)->delete();
    }

    /**
     * Convert a value between units using available conversions.
     */
    public function convert(?string $tenantId, string $fromUnit, string $toUnit, float $value, ?string $catalogItemId = null): ?float
    {
        $f = $this->normalizeUnitSymbol($fromUnit);
        $t = $this->normalizeUnitSymbol($toUnit);

        if ($f === $t) {
            return $value;
        }

        $fromKeys = array_values(array_unique(array_filter([$f, trim($fromUnit)])));
        $toKeys = array_values(array_unique(array_filter([$t, trim($toUnit)])));

        $conversion = UnitConversion::query()
            ->where(function ($q) use ($tenantId) {
                $q->where('tenant_id', $tenantId)->orWhere('is_global', true);
            })
            ->when($catalogItemId, fn ($q) => $q->where('catalog_item_id', $catalogItemId))
            ->whereIn('from_unit', $fromKeys)
            ->whereIn('to_unit', $toKeys)
            ->first();

        if ($conversion) {
            return round($value * (float) $conversion->factor, 6);
        }

        // Try reverse
        $reverse = UnitConversion::query()
            ->where(function ($q) use ($tenantId) {
                $q->where('tenant_id', $tenantId)->orWhere('is_global', true);
            })
            ->when($catalogItemId, fn ($q) => $q->where('catalog_item_id', $catalogItemId))
            ->whereIn('from_unit', $toKeys)
            ->whereIn('to_unit', $fromKeys)
            ->first();

        if ($reverse && (float) $reverse->factor > 0) {
            return round($value / (float) $reverse->factor, 6);
        }

        return null;
    }

    /**
     * Calculate cost per usage unit for a catalog item.
     */
    public function costPerUsageUnit(CatalogItem $item): ?float
    {
        if (!$item->cost_per_purchase_unit || !$item->purchase_unit || !$item->usage_unit) {
            return null;
        }

        $converted = $this->convert(
            $item->tenant_id,
            $item->purchase_unit,
            $item->usage_unit,
            1.0,
            $item->id
        );

        if (!$converted || $converted <= 0) {
            return null;
        }

        return round((float) $item->cost_per_purchase_unit / $converted, 6);
    }

    /**
     * Import global catalog items into a tenant's catalog.
     */
    public function importGlobalItems(User $actor, array $globalItemIds): Collection
    {
        $imported = collect();

        $globals = CatalogItem::where('is_global', true)
            ->whereIn('id', $globalItemIds)
            ->get();

        foreach ($globals as $global) {
            $existing = CatalogItem::where('tenant_id', $actor->tenant_id)
                ->where('sku', $global->sku)
                ->where('name', $global->name)
                ->first();

            if ($existing) {
                continue;
            }

            $copy = $global->replicate(['id', 'is_global', 'tenant_id']);
            $copy->tenant_id = $actor->tenant_id;
            $copy->is_global = false;
            $copy->save();

            $imported->push($copy);
        }

        return $imported;
    }
}
