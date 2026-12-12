<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Services\StaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvitationAcceptController extends Controller
{
    public function __construct(
        private readonly StaffService $staffService,
    ) {}

    /**
     * POST /v1/auth/accept-invitation — public endpoint.
     * Accepts a staff invitation and creates the user account.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token'    => ['required', 'string', 'size:64'],
            'name'     => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $result = $this->staffService->acceptInvitation($validated['token'], $validated);

        return response()->json([
            'message' => 'Account created successfully.',
            'token'   => $result['token'],
            'user'    => $result['user'],
        ], 201);
    }
}
