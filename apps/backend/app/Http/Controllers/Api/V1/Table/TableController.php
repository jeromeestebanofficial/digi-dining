<?php

namespace App\Http\Controllers\Api\V1\Table;

use App\Http\Controllers\Controller;
use App\Http\Requests\Table\StoreTableRequest;
use App\Http\Requests\Table\UpdateTableRequest;
use App\Models\BranchSettings;
use App\Models\Order;
use App\Models\QrCode;
use App\Models\RestaurantTable;
use App\Models\TableSession;
use App\Services\TableSessionService;
use App\Support\ActiveBranch;
use App\Support\CustomerOrderingUrl;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class TableController extends Controller
{
    // ── Helpers ───────────────────────────────────────────────────

    private function qrExpiresAt(string $branchId): Carbon
    {
        $days = BranchSettings::where('branch_id', $branchId)
            ->where('key', 'qr_code_expiry_days')
            ->value('value');

        if ($days && is_numeric($days) && (int) $days > 0) {
            return now()->addDays((int) $days);
        }

        return now()->addYears(10);
    }

    /**
     * Resolve branch via ActiveBranch and return a scoped query.
     */
    private function scopedQuery(Request $request)
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id') ?? $request->input('branch_id'));

        return RestaurantTable::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId);
    }

    private function formatTable(RestaurantTable $table): array
    {
        $qr = $table->activeQrCode;
        $session = TableSession::where('table_id', $table->id)
            ->where('status', 'active')
            ->latest('opened_at')
            ->first();

        return [
            'id' => $table->id,
            'tenant_id' => $table->tenant_id,
            'branch_id' => $table->branch_id,
            'name' => $table->name,
            'capacity' => $table->capacity,
            'is_active' => $table->is_active,
            'active_session_count' => $table->activeSessions()->count(),
            'active_session' => $session ? $this->formatSession($session) : null,
            'active_qr_code' => $qr ? $this->formatQr($qr) : null,
            'deleted_at' => $table->deleted_at?->toIso8601String(),
            'created_at' => $table->created_at?->toIso8601String(),
            'updated_at' => $table->updated_at?->toIso8601String(),
        ];
    }

    private function formatSession(TableSession $session): array
    {
        return [
            'id' => $session->id,
            'status' => $session->status,
            'opened_at' => $session->opened_at?->toIso8601String(),
            'seat_timer_started_at' => $session->seat_timer_started_at?->toIso8601String(),
            'seat_timer_deadline_at' => $session->seat_timer_deadline_at?->toIso8601String(),
        ];
    }

    private function formatQr(QrCode $qr): array
    {
        return [
            'id' => $qr->id,
            'table_id' => $qr->table_id,
            'token' => $qr->token,
            'qr_url' => CustomerOrderingUrl::forQr($qr),
            'is_active' => $qr->is_active,
            'expires_at' => $qr->expires_at?->toIso8601String(),
            'invalidated_at' => $qr->invalidated_at?->toIso8601String(),
            'created_at' => $qr->created_at?->toIso8601String(),
        ];
    }

    /**
     * Seat timer branch flags for table UIs (same values as branch settings; readable with tables.view).
     *
     * @return array{seat_timer_enabled: bool, seat_timer_limit_minutes: string|null, seat_timer_auto_start_on_served: bool}
     */
    private function branchSeatTimerMeta(string $branchId): array
    {
        $keys = ['seat_timer_enabled', 'seat_timer_limit_minutes', 'seat_timer_auto_start_on_served'];
        $rows = BranchSettings::where('branch_id', $branchId)
            ->whereIn('key', $keys)
            ->pluck('value', 'key');

        return [
            'seat_timer_enabled' => ($rows['seat_timer_enabled'] ?? null) === 'true',
            'seat_timer_limit_minutes' => $rows['seat_timer_limit_minutes'] ?? null,
            'seat_timer_auto_start_on_served' => ($rows['seat_timer_auto_start_on_served'] ?? null) === 'true',
        ];
    }

    // ── Endpoints ─────────────────────────────────────────────────

    /**
     * GET /v1/tables?branch_id=xxx
     */
    public function index(Request $request): JsonResponse
    {
        $branchId = ActiveBranch::idOrAbort($request->user(), $request->query('branch_id') ?? $request->input('branch_id'));

        $query = $this->scopedQuery($request)
            ->with(['activeQrCode'])
            ->orderBy('name');

        if ($request->boolean('all')) {
            $tables = $query->get();
        } else {
            $tables = $query->paginate(50);
        }

        $items = ($request->boolean('all') ? $tables : $tables->items());

        return response()->json([
            'data' => collect($items)->map(fn ($t) => $this->formatTable($t))->values(),
            'meta' => $this->branchSeatTimerMeta($branchId),
        ]);
    }

    /**
     * POST /v1/tables
     */
    public function store(StoreTableRequest $request): JsonResponse
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->input('branch_id'));

        $table = RestaurantTable::create([
            'tenant_id' => $user->tenant_id,
            'branch_id' => $branchId,
            'name' => $request->validated()['name'],
            'capacity' => $request->validated()['capacity'] ?? null,
            'is_active' => (bool) ($request->validated()['is_active'] ?? true),
        ]);

        $table->load('activeQrCode');

        return response()->json([
            'message' => 'Table created.',
            'data' => $this->formatTable($table),
        ], 201);
    }

    /**
     * GET /v1/tables/{id}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $table = $this->scopedQuery($request)
            ->with(['activeQrCode', 'activeSessions'])
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        return response()->json([
            'data' => $this->formatTable($table),
            'meta' => $this->branchSeatTimerMeta($table->branch_id),
        ]);
    }

    /**
     * PATCH /v1/tables/{id}
     */
    public function update(UpdateTableRequest $request, string $id): JsonResponse
    {
        $table = $this->scopedQuery($request)
            ->with(['activeQrCode'])
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $validated = $request->validated();
        $isDeactivating = array_key_exists('is_active', $validated) && (bool) $validated['is_active'] === false;

        DB::transaction(function () use ($table, $validated, $isDeactivating): void {
            $table->update($validated);

            if ($isDeactivating) {
                QrCode::where('table_id', $table->id)
                    ->where('is_active', 1)
                    ->update(['is_active' => 0, 'invalidated_at' => now()]);
            }
        });

        return response()->json([
            'message' => 'Table updated.',
            'data' => $this->formatTable($table->fresh(['activeQrCode'])),
        ]);
    }

    /**
     * DELETE /v1/tables/{id}
     *
     * Soft-deletes the table and invalidates all active QR codes atomically.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $table = $this->scopedQuery($request)->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        DB::transaction(function () use ($table): void {
            QrCode::where('table_id', $table->id)
                ->where('is_active', 1)
                ->update(['is_active' => 0, 'invalidated_at' => now()]);

            $table->update(['is_active' => 0]);
            $table->delete();
        });

        return response()->json(['message' => 'Table deactivated.']);
    }

    /**
     * POST /v1/tables/{id}/qr
     *
     * Generate a fresh QR code for this table (invalidates any existing active one).
     */
    public function generateQrCode(Request $request, string $id): JsonResponse
    {
        $table = $this->scopedQuery($request)
            ->where('is_active', true)
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found or inactive.'], 404);
        }

        $qr = DB::transaction(function () use ($table, $request): QrCode {
            QrCode::where('table_id', $table->id)
                ->where('is_active', 1)
                ->update(['is_active' => 0, 'invalidated_at' => now()]);

            return QrCode::create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $table->tenant_id,
                'branch_id' => $table->branch_id,
                'table_id' => $table->id,
                'token' => Str::random(64),
                'is_active' => 1,
                'generated_by' => $request->user()->id,
                'expires_at' => $this->qrExpiresAt($table->branch_id),
            ]);
        });

        return response()->json(['data' => $this->formatQr($qr)], 201);
    }

    /**
     * POST /v1/tables/{id}/qr/regenerate
     *
     * Explicitly regenerate the QR code — identical logic to generate but
     * semantically distinct (old code MUST exist and be invalidated).
     */
    public function regenerateQrCode(Request $request, string $id): JsonResponse
    {
        $table = $this->scopedQuery($request)
            ->where('is_active', true)
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found or inactive.'], 404);
        }

        $qr = DB::transaction(function () use ($table, $request): QrCode {
            QrCode::where('table_id', $table->id)
                ->where('is_active', 1)
                ->update(['is_active' => 0, 'invalidated_at' => now()]);

            return QrCode::create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $table->tenant_id,
                'branch_id' => $table->branch_id,
                'table_id' => $table->id,
                'token' => Str::random(64),
                'is_active' => 1,
                'generated_by' => $request->user()->id,
                'expires_at' => $this->qrExpiresAt($table->branch_id),
            ]);
        });

        return response()->json(['data' => $this->formatQr($qr)]);
    }

    /**
     * POST /v1/tables/{id}/transfer
     *
     * Move the active session and all its active orders to target_table_id.
     */
    public function transfer(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'target_table_id' => 'required|uuid',
        ]);

        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id') ?? $request->input('branch_id'));

        $sourceTable = RestaurantTable::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->find($id);

        if (! $sourceTable) {
            return response()->json(['message' => 'Source table not found.'], 404);
        }

        $targetTable = RestaurantTable::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->where('is_active', 1)
            ->find($validated['target_table_id']);

        if (! $targetTable) {
            return response()->json(['message' => 'Target table not found or inactive.'], 404);
        }

        if ($sourceTable->id === $targetTable->id) {
            return response()->json(['message' => 'Source and target tables must differ.'], 422);
        }

        $session = TableSession::where('table_id', $sourceTable->id)
            ->where('status', 'active')
            ->latest('opened_at')
            ->first();

        if (! $session) {
            return response()->json(['message' => 'No active session on this table.'], 404);
        }

        DB::transaction(function () use ($session, $targetTable): void {
            $session->update(['table_id' => $targetTable->id]);

            Order::where('session_id', $session->id)
                ->whereNotIn('status', ['served', 'cancelled', 'void'])
                ->update(['table_id' => $targetTable->id]);
        });

        return response()->json([
            'message' => 'Table transferred.',
            'source_table' => $this->formatTable($sourceTable->fresh(['activeQrCode'])),
            'target_table' => $this->formatTable($targetTable->fresh(['activeQrCode'])),
        ]);
    }

    /**
     * POST /v1/tables/{id}/session/end
     *
     * Closes all active table sessions so the table shows as available. New POS / QR orders create a fresh session.
     * Blocked while the table still has orders not in a terminal kitchen state.
     */
    public function endSessions(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id') ?? $request->input('branch_id'));

        $table = RestaurantTable::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $terminalStatuses = ['served', 'canceled', 'voided'];

        $hasOpenOrders = Order::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->where('table_id', $table->id)
            ->whereNotIn('status', $terminalStatuses)
            ->exists();

        if ($hasOpenOrders) {
            return response()->json([
                'message' => 'Complete or cancel open orders for this table before marking it available.',
            ], 422);
        }

        $hadActive = TableSession::where('table_id', $table->id)
            ->where('status', 'active')
            ->exists();

        if ($hadActive) {
            DB::transaction(function () use ($table): void {
                TableSession::where('table_id', $table->id)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'closed',
                        'closed_at' => now(),
                        'seat_timer_started_at' => null,
                        'seat_timer_deadline_at' => null,
                    ]);
            });
        }

        return response()->json([
            'message' => $hadActive ? 'Table is now available.' : 'Table is already available (no active session).',
            'data' => $this->formatTable($table->fresh(['activeQrCode'])),
            'meta' => $this->branchSeatTimerMeta($branchId),
        ]);
    }

    /**
     * POST /v1/tables/{id}/session/start
     *
     * Manually open an active table session when guests did not scan QR or POS did not attach an order (floor view).
     */
    public function startSession(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id') ?? $request->input('branch_id'));

        $table = RestaurantTable::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        try {
            app(TableSessionService::class)->ensureActiveSession($user->tenant_id, $branchId, $id, $user);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Table marked occupied.',
            'data' => $this->formatTable($table->fresh(['activeQrCode'])),
            'meta' => $this->branchSeatTimerMeta($branchId),
        ]);
    }

    /**
     * POST /v1/tables/{id}/session/timer/start
     */
    public function timerStart(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id') ?? $request->input('branch_id'));

        $table = RestaurantTable::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $timerEnabled = BranchSettings::where('branch_id', $branchId)
            ->where('key', 'seat_timer_enabled')
            ->value('value');

        if ($timerEnabled !== 'true') {
            return response()->json(['message' => 'Seat timer is not enabled for this branch.'], 422);
        }

        $minutes = (int) (BranchSettings::where('branch_id', $branchId)
            ->where('key', 'seat_timer_limit_minutes')
            ->value('value') ?? 0);

        $session = TableSession::where('table_id', $table->id)
            ->where('status', 'active')
            ->latest('opened_at')
            ->first();

        if (! $session) {
            return response()->json(['message' => 'No active session on this table.'], 404);
        }

        $deadline = $minutes > 0 ? now()->addMinutes($minutes) : null;

        $session->update([
            'seat_timer_started_at' => now(),
            'seat_timer_deadline_at' => $deadline,
        ]);

        return response()->json([
            'message' => 'Timer started.',
            'data' => $this->formatSession($session->fresh()),
        ]);
    }

    /**
     * POST /v1/tables/{id}/session/timer/stop
     */
    public function timerStop(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        $branchId = ActiveBranch::idOrAbort($user, $request->query('branch_id') ?? $request->input('branch_id'));

        $table = RestaurantTable::where('tenant_id', $user->tenant_id)
            ->where('branch_id', $branchId)
            ->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $session = TableSession::where('table_id', $table->id)
            ->where('status', 'active')
            ->latest('opened_at')
            ->first();

        if (! $session) {
            return response()->json(['message' => 'No active session on this table.'], 404);
        }

        $session->update([
            'seat_timer_started_at' => null,
            'seat_timer_deadline_at' => null,
        ]);

        return response()->json([
            'message' => 'Timer stopped.',
            'data' => $this->formatSession($session->fresh()),
        ]);
    }

    /**
     * GET /v1/tables/{id}/session
     */
    public function activeSession(Request $request, string $id): JsonResponse
    {
        $table = $this->scopedQuery($request)->find($id);

        if (! $table) {
            return response()->json(['message' => 'Table not found.'], 404);
        }

        $session = TableSession::where('table_id', $table->id)
            ->where('status', 'active')
            ->latest('opened_at')
            ->first();

        if (! $session) {
            return response()->json(['message' => 'No active session for this table.'], 404);
        }

        return response()->json([
            'data' => [
                'id' => $session->id,
                'table_id' => $session->table_id,
                'token' => $session->token,
                'status' => $session->status,
                'opened_at' => $session->opened_at?->toIso8601String(),
                'closed_at' => $session->closed_at?->toIso8601String(),
                'expires_at' => $session->expires_at?->toIso8601String(),
            ],
        ]);
    }
}
