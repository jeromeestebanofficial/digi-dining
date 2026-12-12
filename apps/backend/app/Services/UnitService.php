<?php

namespace App\Services;

use App\Models\UnitConversion;
use App\Models\User;
use Illuminate\Support\Collection;

class UnitService
{
    /**
     * Standard measurement units available system-wide.
     */
    private const STANDARD_UNITS = [
        ['name' => 'Kilogram',    'symbol' => 'kg',    'group' => 'weight'],
        ['name' => 'Gram',        'symbol' => 'g',     'group' => 'weight'],
        ['name' => 'Milligram',   'symbol' => 'mg',    'group' => 'weight'],
        ['name' => 'Pound',       'symbol' => 'lb',    'group' => 'weight'],
        ['name' => 'Ounce',       'symbol' => 'oz',    'group' => 'weight'],
        ['name' => 'Liter',       'symbol' => 'L',     'group' => 'volume'],
        ['name' => 'Milliliter',  'symbol' => 'mL',    'group' => 'volume'],
        ['name' => 'Gallon',      'symbol' => 'gal',   'group' => 'volume'],
        ['name' => 'Cup',         'symbol' => 'cup',   'group' => 'volume'],
        ['name' => 'Tablespoon',  'symbol' => 'tbsp',  'group' => 'volume'],
        ['name' => 'Teaspoon',    'symbol' => 'tsp',   'group' => 'volume'],
        ['name' => 'Piece',       'symbol' => 'pc',    'group' => 'count'],
        ['name' => 'Dozen',       'symbol' => 'dz',    'group' => 'count'],
        ['name' => 'Box',         'symbol' => 'box',   'group' => 'packaging'],
        ['name' => 'Bag',         'symbol' => 'bag',   'group' => 'packaging'],
        ['name' => 'Bottle',      'symbol' => 'btl',   'group' => 'packaging'],
        ['name' => 'Can',         'symbol' => 'can',   'group' => 'packaging'],
        ['name' => 'Pack',        'symbol' => 'pack',  'group' => 'packaging'],
        ['name' => 'Case',        'symbol' => 'case',  'group' => 'packaging'],
        ['name' => 'Slice',       'symbol' => 'slice', 'group' => 'portion'],
        ['name' => 'Portion',     'symbol' => 'ptn',   'group' => 'portion'],
        ['name' => 'Serving',     'symbol' => 'srv',   'group' => 'portion'],
    ];

    /**
     * List all available units: standard + tenant-custom conversions.
     */
    public function list(User $actor): array
    {
        $standard = collect(self::STANDARD_UNITS)->map(fn ($u, $i) => [
            'id'         => 'std_' . $u['symbol'],
            'name'       => $u['name'],
            'symbol'     => $u['symbol'],
            'group'      => $u['group'],
            'is_custom'  => false,
            'created_at' => null,
            'updated_at' => null,
        ])->values();

        $conversions = UnitConversion::query()
            ->where(function ($q) use ($actor) {
                $q->where('tenant_id', $actor->tenant_id)
                  ->orWhere('is_global', true);
            })
            ->get();

        return [
            'units'       => $standard,
            'conversions' => $conversions,
        ];
    }

    /**
     * Create a unit conversion (the real value behind "units").
     */
    public function create(User $actor, array $data): UnitConversion
    {
        return UnitConversion::create([
            'tenant_id'       => $data['is_global'] ?? false ? null : $actor->tenant_id,
            'catalog_item_id' => $data['catalog_item_id'] ?? null,
            'from_unit'       => $data['from_unit'],
            'to_unit'         => $data['to_unit'],
            'factor'          => $data['factor'],
            'is_global'       => $data['is_global'] ?? false,
        ]);
    }

    /**
     * Show a specific conversion.
     */
    public function show(string $id): UnitConversion
    {
        return UnitConversion::findOrFail($id);
    }

    /**
     * Update a conversion.
     */
    public function update(string $id, array $data): UnitConversion
    {
        $conversion = UnitConversion::findOrFail($id);
        $conversion->update($data);
        return $conversion->fresh();
    }

    /**
     * Delete a conversion.
     */
    public function delete(string $id): void
    {
        UnitConversion::findOrFail($id)->delete();
    }
}
