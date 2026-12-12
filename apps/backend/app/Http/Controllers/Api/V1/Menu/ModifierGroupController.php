<?php

namespace App\Http\Controllers\Api\V1\Menu;

use App\Http\Controllers\Controller;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Support\BranchAccess;
use App\Support\MenuCache;
use Illuminate\Validation\Rule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ModifierGroupController extends Controller
{
    // ── Modifier Groups ────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $user     = $request->user();
        $branchId = BranchAccess::resolveListBranchId($user, $request->query('branch_id'));

        $query = ModifierGroup::where('tenant_id', $user->tenant_id)
            ->with(['modifiers' => fn ($q) => $q->orderBy('sort_order')])
            ->orderBy('sort_order');

        if ($branchId !== null && $branchId !== '') {
            $query->where('branch_id', $branchId);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'branch_id'      => ['nullable', 'string'],
            'name'           => ['required', 'string', 'max:100'],
            'is_required'    => ['boolean'],
            'min_selections' => ['nullable', 'integer', 'min:0'],
            'max_selections' => ['nullable', 'integer', 'min:1'],
            'sort_order'     => ['nullable', 'integer'],
            'modifiers'      => ['nullable', 'array'],
            'modifiers.*.name'             => ['required', 'string', 'max:100'],
            'modifiers.*.price_adjustment' => ['required', 'numeric'],
            'modifiers.*.is_active'        => ['boolean'],
        ]);

        $branchId = $validated['branch_id'] ?? $user->branch_id;
        if (! $branchId) {
            return response()->json(['message' => 'branch_id is required.'], 422);
        }

        BranchAccess::assertResourceBranch($user, (string) $branchId);

        $group = ModifierGroup::create([
            'tenant_id'      => $user->tenant_id,
            'branch_id'      => $branchId,
            'name'           => $validated['name'],
            'is_required'    => $validated['is_required'] ?? false,
            'min_selections' => $validated['min_selections'] ?? 0,
            'max_selections' => $validated['max_selections'] ?? 1,
            'sort_order'     => $validated['sort_order'] ?? 0,
        ]);

        if (!empty($validated['modifiers'])) {
            foreach ($validated['modifiers'] as $i => $m) {
                Modifier::create([
                    'tenant_id'         => $user->tenant_id,
                    'branch_id'         => $branchId,
                    'modifier_group_id' => $group->id,
                    'name'              => $m['name'],
                    'price_adjustment'  => $m['price_adjustment'],
                    'is_active'         => $m['is_active'] ?? true,
                    'sort_order'        => $i,
                ]);
            }
        }

        MenuCache::invalidateBranch($user->tenant_id, $branchId);

        return response()->json(['data' => $group->load('modifiers')], 201);
    }

    public function show(string $id, Request $request): JsonResponse
    {
        $user  = $request->user();
        $group = ModifierGroup::where('tenant_id', $user->tenant_id)
            ->with(['modifiers' => fn ($q) => $q->orderBy('sort_order')])
            ->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $group->branch_id);

        return response()->json(['data' => $group]);
    }

    public function update(string $id, Request $request): JsonResponse
    {
        $user  = $request->user();
        $group = ModifierGroup::where('tenant_id', $user->tenant_id)->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $group->branch_id);

        $validated = $request->validate([
            'name'           => ['sometimes', 'string', 'max:100'],
            'is_required'    => ['boolean'],
            'min_selections' => ['nullable', 'integer', 'min:0'],
            'max_selections' => ['nullable', 'integer', 'min:1'],
            'sort_order'     => ['nullable', 'integer'],
        ]);

        $group->update($validated);
        MenuCache::invalidateBranch($user->tenant_id, $group->branch_id);

        return response()->json(['data' => $group->load('modifiers')]);
    }

    public function destroy(string $id, Request $request): JsonResponse
    {
        $user  = $request->user();
        $group = ModifierGroup::where('tenant_id', $user->tenant_id)->findOrFail($id);

        BranchAccess::assertResourceBranch($user, $group->branch_id);

        $group->delete();
        MenuCache::invalidateBranch($user->tenant_id, $group->branch_id);

        return response()->json(['message' => 'Modifier group deleted.']);
    }

    // ── Modifiers (nested) ─────────────────────────────────────────────────

    public function addModifier(string $groupId, Request $request): JsonResponse
    {
        $user  = $request->user();
        $group = ModifierGroup::where('tenant_id', $user->tenant_id)->findOrFail($groupId);

        BranchAccess::assertResourceBranch($user, $group->branch_id);

        $validated = $request->validate([
            'name'             => ['required', 'string', 'max:100'],
            'price_adjustment' => ['required', 'numeric'],
            'is_active'        => ['boolean'],
            'sort_order'       => ['nullable', 'integer'],
        ]);

        $modifier = Modifier::create(array_merge($validated, [
            'tenant_id'         => $user->tenant_id,
            'branch_id'         => $group->branch_id,
            'modifier_group_id' => $group->id,
            'is_active'         => $validated['is_active'] ?? true,
            'sort_order'        => $validated['sort_order'] ?? $group->modifiers()->count(),
        ]));
        MenuCache::invalidateBranch($user->tenant_id, $group->branch_id);

        return response()->json(['data' => $modifier], 201);
    }

    public function updateModifier(string $groupId, string $modifierId, Request $request): JsonResponse
    {
        $user  = $request->user();
        $group = ModifierGroup::where('tenant_id', $user->tenant_id)->findOrFail($groupId);

        BranchAccess::assertResourceBranch($user, $group->branch_id);

        $modifier = Modifier::where('tenant_id', $user->tenant_id)
            ->where('modifier_group_id', $groupId)
            ->findOrFail($modifierId);

        $validated = $request->validate([
            'name'             => ['sometimes', 'string', 'max:100'],
            'price_adjustment' => ['sometimes', 'numeric'],
            'is_active'        => ['boolean'],
            'sort_order'       => ['nullable', 'integer'],
        ]);

        $modifier->update($validated);
        MenuCache::invalidateBranch($user->tenant_id, $modifier->branch_id);

        return response()->json(['data' => $modifier]);
    }

    public function deleteModifier(string $groupId, string $modifierId, Request $request): JsonResponse
    {
        $user  = $request->user();
        $group = ModifierGroup::where('tenant_id', $user->tenant_id)->findOrFail($groupId);

        BranchAccess::assertResourceBranch($user, $group->branch_id);

        $modifier = Modifier::where('tenant_id', $user->tenant_id)
            ->where('modifier_group_id', $groupId)
            ->findOrFail($modifierId);

        $modifier->delete();
        MenuCache::invalidateBranch($user->tenant_id, $modifier->branch_id);

        return response()->json(['message' => 'Modifier deleted.']);
    }

    // ── Item ↔ Modifier Group attachment ──────────────────────────────────

    public function attachToItem(string $itemId, Request $request): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            'modifier_group_id' => [
                'required',
                'string',
                Rule::exists('modifier_groups', 'id')->where('tenant_id', $user->tenant_id),
            ],
            'sort_order'        => ['nullable', 'integer'],
        ]);

        $item = \App\Models\MenuItem::where('tenant_id', $user->tenant_id)->findOrFail($itemId);

        BranchAccess::assertResourceBranch($user, $item->branch_id);

        $group = ModifierGroup::where('tenant_id', $user->tenant_id)
            ->where('id', $request->modifier_group_id)
            ->firstOrFail();

        if ((string) $group->branch_id !== (string) $item->branch_id) {
            abort(422, 'Modifier group and menu item must belong to the same branch.');
        }

        $item->modifierGroups()->syncWithoutDetaching([
            $request->modifier_group_id => ['sort_order' => $request->sort_order ?? 0],
        ]);
        MenuCache::invalidateBranch($user->tenant_id, $item->branch_id);

        return response()->json(['data' => $item->load('modifierGroups.modifiers')]);
    }

    public function detachFromItem(string $itemId, string $groupId, Request $request): JsonResponse
    {
        $user = $request->user();
        $item = \App\Models\MenuItem::where('tenant_id', $user->tenant_id)->findOrFail($itemId);

        BranchAccess::assertResourceBranch($user, $item->branch_id);

        $group = ModifierGroup::where('tenant_id', $user->tenant_id)->findOrFail($groupId);
        if ((string) $group->branch_id !== (string) $item->branch_id) {
            abort(422, 'Modifier group and menu item must belong to the same branch.');
        }

        $item->modifierGroups()->detach($groupId);
        MenuCache::invalidateBranch($user->tenant_id, $item->branch_id);

        return response()->json(['message' => 'Modifier group detached.']);
    }
}
