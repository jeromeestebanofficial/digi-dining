<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\StaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffController extends Controller
{
    public function __construct(
        private readonly StaffService $staffService,
    ) {}

    /**
     * GET /v1/staff — list staff members.
     */
    public function index(Request $request): JsonResponse
    {
        $branchId = $request->query('branch_id');

        $staff = $this->staffService->list($request->user(), $branchId);

        return response()->json([
            'data' => $staff->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'role' => $u->role?->name,
                'role_id' => $u->role_id,
                'branch_id' => $u->branch_id,
                'branch' => $u->branch?->name,
                'is_active' => (bool) $u->is_active,
                'last_login_at' => $u->last_login_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * GET /v1/staff/roles — list available roles for this tenant.
     */
    public function roles(Request $request): JsonResponse
    {
        $roles = Role::where('tenant_id', $request->user()->tenant_id)
            ->where('is_system', true)
            ->orderByRaw("FIELD(name, 'owner', 'manager', 'staff')")
            ->get(['id', 'name', 'display_name']);

        return response()->json(['data' => $roles]);
    }

    /**
     * POST /v1/staff/invite — send a staff invitation.
     */
    public function invite(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role_id' => ['required', 'string', 'size:36'],
            'branch_id' => ['required', 'string', 'size:36'],
        ]);

        $invitation = $this->staffService->invite($request->user(), $validated);
        $deliveryMode = (string) ($invitation->getAttribute('delivery_mode') ?? 'queued');
        $message = $deliveryMode === 'queued'
            ? 'Invitation created. Email is queued and will be delivered shortly.'
            : 'Invitation sent successfully.';

        return response()->json([
            'message' => $message,
            'data' => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'status' => $invitation->status,
                'expires_at' => $invitation->expires_at->toIso8601String(),
                'delivery_mode' => $deliveryMode,
            ],
        ], 201);
    }

    /**
     * GET /v1/staff/invitations — list pending invitations.
     */
    public function invitations(Request $request): JsonResponse
    {
        $invitations = $this->staffService->listInvitations($request->user());

        return response()->json([
            'data' => $invitations->map(fn ($inv) => [
                'id' => $inv->id,
                'email' => $inv->email,
                'role' => $inv->role?->name,
                'branch' => $inv->branch?->name,
                'branch_id' => $inv->branch_id,
                'invited_by' => $inv->inviter?->name,
                'status' => $inv->status,
                'resend_count' => $inv->resend_count,
                'expires_at' => $inv->expires_at->toIso8601String(),
                'created_at' => $inv->created_at->toIso8601String(),
            ])->values(),
        ]);
    }

    /**
     * POST /v1/staff/invitations/{id}/resend — resend an invitation.
     */
    public function resendInvitation(Request $request, string $id): JsonResponse
    {
        $invitation = $this->staffService->resendInvitation($request->user(), $id);
        $deliveryMode = (string) ($invitation->getAttribute('delivery_mode') ?? 'queued');
        $message = $deliveryMode === 'queued'
            ? 'Invitation re-queued. Email will be sent shortly.'
            : 'Invitation resent.';

        return response()->json([
            'message' => $message,
            'data' => [
                'id' => $invitation->id,
                'resend_count' => $invitation->resend_count,
                'expires_at' => $invitation->expires_at->toIso8601String(),
                'delivery_mode' => $deliveryMode,
            ],
        ]);
    }

    /**
     * POST /v1/staff/{id}/reset-pin
     */
    public function resetPin(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'authorizer_pin' => ['required', 'string', 'digits:6'],
        ]);

        $this->staffService->resetStaffPin($request->user(), $id, $validated['authorizer_pin']);

        return response()->json([
            'message' => 'Staff PIN reset to the default. They must set a new PIN in Security settings.',
        ]);
    }

    /**
     * PATCH /v1/staff/{id}/activate
     */
    public function activate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'authorizer_pin' => ['required', 'string', 'digits:6'],
        ]);

        $user = $this->staffService->activate(
            $request->user(),
            $id,
            $validated['authorizer_pin'],
        );

        return response()->json([
            'message' => 'Staff member activated.',
            'data' => [
                'id' => $user->id,
                'is_active' => (bool) $user->is_active,
            ],
        ]);
    }

    /**
     * PATCH /v1/staff/{id}/deactivate
     */
    public function deactivate(Request $request, int $id): JsonResponse
    {
        $this->staffService->deactivate($request->user(), $id);

        return response()->json(['message' => 'Staff member deactivated.']);
    }

    /**
     * PATCH /v1/staff/{id}/transfer
     */
    public function transfer(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'string', 'size:36'],
        ]);

        $user = $this->staffService->transferBranch($request->user(), $id, $validated['branch_id']);

        return response()->json([
            'message' => 'Staff member transferred.',
            'data' => [
                'id' => $user->id,
                'branch_id' => $user->branch_id,
                'branch' => $user->branch?->name,
            ],
        ]);
    }

    /**
     * PATCH /v1/staff/{id}/role
     */
    public function updateRole(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'role_id' => ['required', 'string', 'size:36'],
        ]);

        $user = $this->staffService->updateRole($request->user(), $id, $validated['role_id']);

        return response()->json([
            'message' => 'Role updated.',
            'data' => [
                'id' => $user->id,
                'role_id' => $user->role_id,
                'role' => $user->role?->name,
            ],
        ]);
    }

    /**
     * GET /v1/staff/{id}/permissions
     */
    public function getPermissions(Request $request, int $id): JsonResponse
    {
        $data = $this->staffService->getPermissions($request->user(), $id);

        return response()->json(['data' => $data]);
    }

    /**
     * PUT /v1/staff/{id}/permissions
     */
    public function updatePermissions(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'overrides' => ['present', 'array'],
            'overrides.*.name' => ['required', 'string', 'max:191'],
            'overrides.*.granted' => ['required', 'boolean'],
        ]);

        $data = $this->staffService->updatePermissions($request->user(), $id, $validated['overrides']);

        return response()->json(['data' => $data]);
    }

    /**
     * GET /v1/staff/roles/permissions
     */
    public function getRolePermissions(Request $request): JsonResponse
    {
        $data = $this->staffService->getRolePermissions($request->user());

        return response()->json(['data' => $data]);
    }

    /**
     * PUT /v1/staff/roles/{roleId}/permissions
     */
    public function updateRolePermissions(Request $request, string $roleId): JsonResponse
    {
        $validated = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['required', 'string', 'max:191'],
        ]);

        $data = $this->staffService->updateRolePermissions($request->user(), $roleId, $validated['permissions']);

        return response()->json(['data' => $data]);
    }
}
