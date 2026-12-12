<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryLot;
use App\Models\StocktakeLine;
use App\Models\StocktakeSession;
use App\Models\TenantSettings;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StocktakeService
{
    public function __construct(
        private readonly InventoryService $inventory,
    ) {}

    public function create(User $actor, array $data): StocktakeSession
    {
        $branchId = (string) ($data['branch_id'] ?? '');
        BranchAccess::assertResourceBranch($actor, $branchId);

        if (array_key_exists('mode', $data) && $data['mode'] !== null && $data['mode'] !== '') {
            $mode = $data['mode'] === StocktakeSession::MODE_BLIND
                ? StocktakeSession::MODE_BLIND
                : StocktakeSession::MODE_GUIDED;
        } else {
            $mode = $this->defaultStocktakeModeForTenant($actor->tenant_id);
        }

        $groupId = isset($data['group_id']) ? trim((string) $data['group_id']) ?: null : null;

        return StocktakeSession::create([
            'tenant_id'     => $actor->tenant_id,
            'branch_id'     => $branchId,
            'user_id'       => $actor->id,
            'status'        => StocktakeSession::STATUS_DRAFT,
            'mode'          => $mode,
            'location_key'  => isset($data['location_key']) ? trim((string) $data['location_key']) ?: null : null,
            'title'         => isset($data['title']) ? trim((string) $data['title']) ?: null : null,
            'group_id'      => $groupId,
        ]);
    }

    /**
     * Upsert draft lines. Each line may target a specific lot (inventory_lot_id) or the
     * aggregate item quantity (inventory_lot_id = null). Within one session an item should
     * use either all lot-level lines or one aggregate line — do not mix.
     *
     * @param  array<int, array{inventory_item_id: string, counted: float|int|string, inventory_lot_id?: string|null, batch_label?: string|null}>  $lines
     */
    public function saveDraftLines(User $actor, string $sessionId, array $lines): StocktakeSession
    {
        $session = $this->loadEditableSession($actor, $sessionId);

        DB::transaction(function () use ($session, $lines, $actor) {
            foreach ($lines as $row) {
                $iid = (string) ($row['inventory_item_id'] ?? '');
                if ($iid === '') {
                    continue;
                }
                $item = InventoryItem::where('tenant_id', $actor->tenant_id)
                    ->where('branch_id', $session->branch_id)
                    ->find($iid);
                if (! $item) {
                    continue;
                }

                $lotId = isset($row['inventory_lot_id']) && $row['inventory_lot_id'] !== ''
                    ? (string) $row['inventory_lot_id']
                    : null;

                if ($lotId !== null) {
                    $lotExists = InventoryLot::where('id', $lotId)
                        ->where('inventory_item_id', $iid)
                        ->exists();
                    if (! $lotExists) {
                        continue;
                    }
                }

                $counted = round((float) ($row['counted'] ?? 0), 3);
                if ($counted < 0) {
                    throw ValidationException::withMessages(['counted' => 'Counted quantity cannot be negative.']);
                }
                $batchLabel = isset($row['batch_label']) ? trim((string) $row['batch_label']) : null;

                StocktakeLine::updateOrCreate(
                    [
                        'stocktake_session_id' => $session->id,
                        'inventory_item_id'    => $iid,
                        'inventory_lot_id'     => $lotId,
                    ],
                    [
                        'counted'      => $counted,
                        'batch_label'  => $batchLabel !== '' ? $batchLabel : null,
                    ]
                );
            }
        });

        return $session->fresh()->load(['lines.inventoryItem.menuItem', 'lines.inventoryItem.catalogItem', 'lines.lot']);
    }

    public function submit(User $actor, string $sessionId): StocktakeSession
    {
        $session = $this->loadEditableSession($actor, $sessionId);

        $lines = $session->lines()->with('inventoryItem.catalogItem', 'lot')->get();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Add at least one counted line before finishing.']);
        }

        $totalLossValue = 0.0;

        DB::transaction(function () use ($session, $lines, &$totalLossValue) {
            foreach ($lines as $line) {
                $item = $line->inventoryItem;
                if (! $item) {
                    continue;
                }

                // Snapshot system qty from lot (if lot-level line) or item total
                if ($line->inventory_lot_id && $line->lot) {
                    $system = (float) $line->lot->quantity;
                } else {
                    $system = (float) $item->quantity;
                }

                $counted = (float) $line->counted;
                $cost = (float) ($item->catalogItem?->cost_per_purchase_unit ?? 0);
                $varianceQty = $counted - $system;
                $valueVar = round($varianceQty * $cost, 2);

                $lossQty = max(0, $system - $counted);
                $lossPct = $system > 0.0001 ? $lossQty / $system : 0.0;
                $lossValue = round($lossQty * $cost, 2);

                $high = ($lossPct > 0.05) || ($lossValue > 50.0);

                $line->update([
                    'system_qty_snapshot' => $system,
                    'unit_cost_snapshot'  => $cost,
                    'value_variance'      => $valueVar,
                    'high_variance'       => $high,
                ]);

                if ($valueVar < 0) {
                    $totalLossValue += abs($valueVar);
                }
            }

            $session->update([
                'status'                 => StocktakeSession::STATUS_PENDING,
                'submitted_at'           => now(),
                'financial_impact_total' => round($totalLossValue, 2),
            ]);
        });

        return $session->fresh()->load(['lines.inventoryItem.menuItem', 'lines.inventoryItem.catalogItem', 'lines.lot']);
    }

    public function approve(User $actor, string $sessionId): StocktakeSession
    {
        $actor->loadMissing('role');
        $rn = $actor->role?->name;
        if ($rn !== 'owner' && $rn !== 'manager') {
            abort(403, 'Only owners or managers can approve stocktakes.');
        }

        $session = StocktakeSession::with('lines')
            ->where('tenant_id', $actor->tenant_id)
            ->findOrFail($sessionId);

        BranchAccess::assertResourceBranch($actor, $session->branch_id);

        if ($session->status !== StocktakeSession::STATUS_PENDING) {
            throw ValidationException::withMessages(['status' => 'Only pending sessions can be approved.']);
        }

        DB::transaction(function () use ($actor, $session) {
            $itemPayload = [];

            foreach ($session->lines as $line) {
                if ($line->inventory_lot_id) {
                    $this->inventory->physicalCountLot($actor, $line->inventory_lot_id, (float) $line->counted);
                } else {
                    $itemPayload[] = [
                        'id'      => $line->inventory_item_id,
                        'counted' => (float) $line->counted,
                    ];
                }
            }

            if (! empty($itemPayload)) {
                $this->inventory->bulkCount($actor, $itemPayload);
            }

            $session->update([
                'status'      => StocktakeSession::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);
        });

        return $session->fresh()->load(['lines.inventoryItem.menuItem', 'lines.inventoryItem.catalogItem', 'lines.lot']);
    }

    public function reject(User $actor, string $sessionId): StocktakeSession
    {
        $actor->loadMissing('role');
        $rn = $actor->role?->name;
        if ($rn !== 'owner' && $rn !== 'manager') {
            abort(403, 'Only owners or managers can reject stocktakes.');
        }

        $session = StocktakeSession::where('tenant_id', $actor->tenant_id)->findOrFail($sessionId);
        BranchAccess::assertResourceBranch($actor, $session->branch_id);

        if ($session->status !== StocktakeSession::STATUS_PENDING) {
            throw ValidationException::withMessages(['status' => 'Only pending sessions can be rejected.']);
        }

        $session->update([
            'status' => StocktakeSession::STATUS_REJECTED,
        ]);

        return $session->fresh();
    }

    public function show(User $actor, string $sessionId): StocktakeSession
    {
        $session = StocktakeSession::with([
            'lines.inventoryItem.menuItem',
            'lines.inventoryItem.catalogItem',
            'lines.lot',
            'user',
            'approver',
        ])
            ->where('tenant_id', $actor->tenant_id)
            ->findOrFail($sessionId);

        BranchAccess::assertResourceBranch($actor, $session->branch_id);

        return $session;
    }

    /**
     * @return Collection<int, StocktakeSession>
     */
    public function index(User $actor, string $branchId, ?string $status): Collection
    {
        BranchAccess::assertResourceBranch($actor, $branchId);

        $q = StocktakeSession::with([
            'lines.inventoryItem.menuItem',
            'lines.inventoryItem.catalogItem',
            'lines.lot',
            'user',
        ])
            ->where('tenant_id', $actor->tenant_id)
            ->where('branch_id', $branchId)
            ->orderByDesc('updated_at');

        if ($status) {
            $q->where('status', $status);
        }

        return $q->limit(100)->get();
    }

    /**
     * Pending sessions for approval dashboard (owner/manager).
     *
     * @return Collection<int, StocktakeSession>
     */
    public function pendingApproval(User $actor, ?string $branchId): Collection
    {
        $actor->loadMissing('role');
        $rn = $actor->role?->name;
        if ($rn !== 'owner' && $rn !== 'manager') {
            abort(403, 'Not authorized to view the approval queue.');
        }

        if (! $branchId) {
            abort(422, 'branch_id is required.');
        }

        return $this->index($actor, $branchId, StocktakeSession::STATUS_PENDING);
    }

    /**
     * @return Collection<int, StocktakeSession>
     */
    public function listForBranch(User $actor, string $branchId, ?string $status): Collection
    {
        return $this->index($actor, $branchId, $status);
    }

    private function defaultStocktakeModeForTenant(string $tenantId): string
    {
        $v = TenantSettings::query()
            ->where('tenant_id', $tenantId)
            ->where('key', 'stocktake_default_mode')
            ->value('value');

        return $v === StocktakeSession::MODE_BLIND
            ? StocktakeSession::MODE_BLIND
            : StocktakeSession::MODE_GUIDED;
    }

    private function loadEditableSession(User $actor, string $sessionId): StocktakeSession
    {
        $session = StocktakeSession::where('tenant_id', $actor->tenant_id)->findOrFail($sessionId);
        BranchAccess::assertResourceBranch($actor, $session->branch_id);

        if ($session->status !== StocktakeSession::STATUS_DRAFT) {
            throw ValidationException::withMessages(['status' => 'Only draft sessions can be edited.']);
        }

        return $session;
    }
}
