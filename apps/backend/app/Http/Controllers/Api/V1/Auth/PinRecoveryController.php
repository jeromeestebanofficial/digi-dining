<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\PinResetRequest;
use App\Services\PinRecoveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PinRecoveryController extends Controller
{
    public function __construct(
        private readonly PinRecoveryService $pinRecovery,
    ) {}

    public function sendEmailOtp(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $this->pinRecovery->sendEmailOtp($user);

        return response()->json([
            'message' => 'We sent a verification code to your email.',
            'data' => $data,
        ]);
    }

    public function verifyEmailOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'otp' => ['required', 'string', 'size:6'],
        ]);

        $user = $request->user();
        $data = $this->pinRecovery->verifyEmailOtp($user, $validated['otp']);

        return response()->json([
            'message' => 'Code verified. You can set a new PIN.',
            'data' => $data,
        ]);
    }

    public function completeEmailRecovery(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recovery_token' => ['required', 'string', 'min:32'],
            'new_pin' => ['required', 'string', 'digits:6'],
            'new_pin_confirmation' => ['required', 'string', 'digits:6'],
        ]);

        $this->pinRecovery->completeEmailRecovery(
            $request->user(),
            $validated['recovery_token'],
            $validated['new_pin'],
            $validated['new_pin_confirmation'],
        );

        return response()->json(['message' => 'Your PIN has been updated.']);
    }

    public function createManagerRequest(Request $request): JsonResponse
    {
        $req = $this->pinRecovery->createManagerResetRequest($request->user());

        return response()->json([
            'message' => 'Managers and owners at your branch have been notified.',
            'data' => [
                'id' => $req->id,
                'status' => $req->status,
                'created_at' => $req->created_at?->toIso8601String(),
            ],
        ]);
    }

    public function listManagerRequests(Request $request): JsonResponse
    {
        $branchId = $request->query('branch_id');
        $branchId = is_string($branchId) ? trim($branchId) : null;

        $list = $this->pinRecovery->listPendingForReviewer($request->user(), $branchId);

        return response()->json([
            'data' => $list->map(fn ($r) => $this->serializeRequest($r))->values(),
        ]);
    }

    public function showManagerRequest(Request $request, string $id): JsonResponse
    {
        $req = $this->pinRecovery->getRequestForReviewer($request->user(), $id);

        return response()->json(['data' => $this->serializeRequest($req, true)]);
    }

    public function approveManagerRequest(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'authorizer_pin' => ['required', 'string', 'digits:6'],
        ]);

        [$req, $applied] = $this->pinRecovery->approveRequest(
            $request->user(),
            $id,
            $validated['authorizer_pin'],
        );

        $msg = $applied
            ? 'PIN reset approved. The staff member can sign in and set a new PIN in Security.'
            : 'This request was already resolved.';

        return response()->json([
            'message' => $msg,
            'data' => $this->serializeRequest($req, true),
        ]);
    }

    public function rejectManagerRequest(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'authorizer_pin' => ['required', 'string', 'digits:6'],
        ]);

        [$req, $applied] = $this->pinRecovery->rejectRequest(
            $request->user(),
            $id,
            $validated['authorizer_pin'],
        );

        $msg = $applied
            ? 'The PIN reset request was declined.'
            : 'This request was already resolved.';

        return response()->json([
            'message' => $msg,
            'data' => $this->serializeRequest($req, true),
        ]);
    }

    private function serializeRequest(PinResetRequest $r, bool $detail = false): array
    {
        $requestor = $r->requestor;
        $out = [
            'id' => $r->id,
            'status' => $r->status,
            'branch_id' => $r->branch_id,
            'branch_name' => $r->branch?->name ?? $requestor?->branch?->name,
            'requestor_user_id' => $r->requestor_user_id,
            'requestor_name' => $requestor?->name,
            'requestor_role' => $requestor?->role?->name,
            'created_at' => $r->created_at?->toIso8601String(),
            'resolved_at' => $r->resolved_at?->toIso8601String(),
            'reviewer_user_id' => $r->reviewer_user_id,
        ];

        if ($detail) {
            $out['reviewer'] = $r->reviewer?->name;
        }

        return $out;
    }
}
