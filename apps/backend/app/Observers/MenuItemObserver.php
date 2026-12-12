<?php

namespace App\Observers;

use App\Models\MenuItem;

class MenuItemObserver
{
    public function updated(MenuItem $menuItem): void
    {
        if (! $menuItem->wasChanged('base_price')) {
            return;
        }

        $base = (float) $menuItem->base_price;

        foreach ($menuItem->variants()->get() as $variant) {
            $adj = (float) $variant->price_adjustment;
            $variant->price = number_format(round($base + $adj, 2), 2, '.', '');
            $variant->saveQuietly();
        }
    }
}
