<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Modifier;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Support\BranchSubdomain;
use App\Support\StorefrontBranchResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StorefrontController extends Controller
{
    /**
     * GET /v1/storefront/{subdomain}
     *
     * Public endpoint — no auth required.
     * Returns everything the storefront page needs in a single request:
     *   - Tenant profile (name, logo, currency, etc.)
     *   - Branches with their active menu (categories → items → variants + modifiers)
     *
     * Cached for 5 minutes per subdomain to handle traffic spikes.
     * Query count (cache miss): 1 tenant + 1 branches + 1 categories + 1 items + 1 variants + 1 modifiers = ~6
     */
    public function show(Request $request, string $subdomain): JsonResponse
    {
        $subdomain = strtolower(trim($subdomain));

        if (! preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $subdomain)) {
            return response()->json(['message' => 'Invalid subdomain.'], 404);
        }

        $ctx = StorefrontBranchResolver::resolve($request, $subdomain);
        if ($ctx === null) {
            return response()->json(['message' => 'Restaurant not found.'], 404);
        }

        /** @var Tenant $tenant */
        $tenant = $ctx['tenant'];
        /** @var Branch $resolvedBranch */
        $resolvedBranch = $ctx['branch'];

        $cacheKey = 'storefront:public:'.$tenant->id.':'.$resolvedBranch->id;

        $data = Cache::remember($cacheKey, 300, function () use ($resolvedBranch, $tenant) {
            $branch = Branch::query()
                ->withoutGlobalScope('tenant')
                ->whereKey($resolvedBranch->id)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first(['id', 'tenant_id', 'name', 'storefront_slug', 'address', 'city', 'country', 'latitude', 'longitude', 'timezone', 'currency']);

            if ($branch === null) {
                return null;
            }

            if ((string) $branch->tenant_id !== (string) $tenant->id || ! $tenant->is_active) {
                return null;
            }

            $branches = collect([$branch]);

            $branchIds = $branches->pluck('id');

            // Load all active categories for all branches in one query.
            $categories = MenuCategory::where('tenant_id', $tenant->id)
                ->whereIn('branch_id', $branchIds)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get(['id', 'branch_id', 'name', 'description', 'image_path', 'sort_order']);

            $categoryIds = $categories->pluck('id');

            // Load all active items for those categories.
            $items = MenuItem::where('tenant_id', $tenant->id)
                ->whereIn('category_id', $categoryIds)
                ->where('is_active', true)
                ->where('is_out_of_stock', false)
                ->orderBy('sort_order')
                ->get([
                    'id', 'category_id', 'branch_id', 'name', 'description',
                    'base_price', 'image_path', 'sort_order',
                ]);

            $itemIds = $items->pluck('id');

            // Load variants and modifier groups in parallel-style (2 queries).
            $variants = $itemIds->isNotEmpty()
                ? MenuItemVariant::whereIn('menu_item_id', $itemIds)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get(['id', 'menu_item_id', 'name', 'price', 'price_adjustment', 'sort_order'])
                : collect();

            $modifierGroups = $itemIds->isNotEmpty()
                ? DB::table('menu_item_modifier_groups')
                    ->join('modifier_groups', 'modifier_groups.id', '=', 'menu_item_modifier_groups.modifier_group_id')
                    ->whereIn('menu_item_modifier_groups.menu_item_id', $itemIds)
                    ->whereNull('modifier_groups.deleted_at')
                    ->select([
                        'modifier_groups.id',
                        'modifier_groups.name',
                        'modifier_groups.is_required',
                        'modifier_groups.min_selections',
                        'modifier_groups.max_selections',
                        'menu_item_modifier_groups.menu_item_id',
                        'menu_item_modifier_groups.sort_order',
                    ])
                    ->orderBy('menu_item_modifier_groups.sort_order')
                    ->get()
                : collect();

            $modifierGroupIds = $modifierGroups->pluck('id')->unique();

            $modifiers = $modifierGroupIds->isNotEmpty()
                ? Modifier::whereIn('modifier_group_id', $modifierGroupIds)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get(['id', 'modifier_group_id', 'name', 'price_adjustment', 'sort_order'])
                : collect();

            // ── Assemble the nested structure in PHP (no N+1) ──

            // Group modifiers by group.
            $modifiersByGroup = $modifiers->groupBy('modifier_group_id');

            // Attach modifiers to modifier groups, then group by item.
            $mgByItem = $modifierGroups->groupBy('menu_item_id')->map(function ($groups) use ($modifiersByGroup) {
                return $groups->map(fn ($g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'is_required' => (bool) $g->is_required,
                    'min_selections' => (int) $g->min_selections,
                    'max_selections' => (int) $g->max_selections,
                    'modifiers' => ($modifiersByGroup[$g->id] ?? collect())->map(fn ($m) => [
                        'id' => $m->id,
                        'name' => $m->name,
                        'price_adjustment' => $m->price_adjustment,
                    ])->values()->all(),
                ])->values()->all();
            });

            // Group variants by item.
            $variantsByItem = $variants->groupBy('menu_item_id');

            // Attach variants + modifiers to items, group by category.
            $itemsByCat = $items->groupBy('category_id')->map(function ($catItems) use ($variantsByItem, $mgByItem) {
                return $catItems->map(fn ($item) => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'description' => $item->description,
                    'base_price' => $item->base_price,
                    'image_path' => $item->image_path,
                    'variants' => ($variantsByItem[$item->id] ?? collect())->map(fn ($v) => [
                        'id' => $v->id,
                        'name' => $v->name,
                        'price' => $v->price,
                        'price_adjustment' => $v->price_adjustment,
                    ])->values()->all(),
                    'modifier_groups' => $mgByItem[$item->id] ?? [],
                ])->values()->all();
            });

            // Group categories by branch.
            $catsByBranch = $categories->groupBy('branch_id');

            // Assemble branches with nested categories → items.
            $branchData = $branches->map(fn ($branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'subdomain' => (string) ($branch->storefront_slug ?: BranchSubdomain::fromBranch($branch)),
                'address' => $branch->address,
                'city' => $branch->city,
                'country' => $branch->country,
                'latitude' => $branch->latitude,
                'longitude' => $branch->longitude,
                'currency' => $branch->currency,
                'categories' => ($catsByBranch[$branch->id] ?? collect())->map(fn ($cat) => [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'description' => $cat->description,
                    'image_path' => $cat->image_path,
                    'items' => $itemsByCat[$cat->id] ?? [],
                ])->values()->all(),
            ])->values()->all();

            $payload = [
                'tenant' => [
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'subdomain' => $tenant->subdomain,
                    'logo_path' => $tenant->logo_path,
                    'email' => $tenant->email,
                    'phone' => $tenant->phone,
                    'country' => $tenant->country,
                    'currency' => $tenant->currency,
                ],
                'branches' => $branchData,
            ];

            // Cache must store plain arrays only — nested Collections break serialize/unserialize
            // (clients can see __PHP_Incomplete_Class / Collection stubs in JSON).
            $json = json_encode($payload, JSON_THROW_ON_ERROR);

            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        });

        if ($data === null) {
            StorefrontBranchResolver::forgetPublicPayloadCache((string) $tenant->id, (string) $resolvedBranch->id);

            return response()->json(['message' => 'Restaurant not found.'], 404);
        }

        // Payment config is fetched fresh (not cached) so toggles take effect immediately.
        $paymentSettings = TenantSettings::where('tenant_id', $tenant->id)
            ->whereIn('key', ['guest_payment_enable_cashier', 'guest_payment_enable_card', 'stripe_publishable_key'])
            ->get()->pluck('value', 'key');

        $cardEnabled = ($paymentSettings->get('guest_payment_enable_card', 'false') === 'true');

        $data['payment_config'] = [
            'enable_cashier' => ($paymentSettings->get('guest_payment_enable_cashier', 'true') !== 'false'),
            'enable_card' => $cardEnabled,
            'stripe_publishable_key' => $cardEnabled ? ($paymentSettings->get('stripe_publishable_key', '') ?: null) : null,
        ];

        return response()->json($data);
    }
}
