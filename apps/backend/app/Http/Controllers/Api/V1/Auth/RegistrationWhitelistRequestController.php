<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\RegistrationWhitelistEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/auth/whitelist-request
 */
class RegistrationWhitelistRequestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'job_title' => ['required', 'string', 'min:2', 'max:160'],
            'branch_band' => ['required', 'string', Rule::in(RegistrationWhitelistEntry::BRANCH_BANDS)],
            'pain_point' => ['required', 'string', Rule::in(RegistrationWhitelistEntry::PAIN_POINTS)],
        ]);

        $email = strtolower(trim($validated['email']));

        /** @var RegistrationWhitelistEntry|null $row */
        $row = RegistrationWhitelistEntry::query()->where('email', $email)->first();

        if ($row && $row->status === RegistrationWhitelistEntry::STATUS_APPROVED) {
            // Do not leak whether they already have an unused invite or completed registration.
            return $this->genericSuccessResponse();
        }

        if ($row && $row->status === RegistrationWhitelistEntry::STATUS_REJECTED) {
            $row->update([
                'job_title' => $validated['job_title'],
                'branch_band' => $validated['branch_band'],
                'pain_point' => $validated['pain_point'],
                'status' => RegistrationWhitelistEntry::STATUS_PENDING,
                'invite_token_hash' => null,
                'invite_expires_at' => null,
                'invite_sent_at' => null,
                'reviewed_at' => null,
                'reviewed_by_platform_admin_id' => null,
            ]);

            return $this->genericSuccessResponse();
        }

        if ($row && $row->status === RegistrationWhitelistEntry::STATUS_PENDING) {
            $row->update([
                'job_title' => $validated['job_title'],
                'branch_band' => $validated['branch_band'],
                'pain_point' => $validated['pain_point'],
            ]);

            return $this->genericSuccessResponse();
        }

        RegistrationWhitelistEntry::create([
            'email' => $email,
            'job_title' => $validated['job_title'],
            'branch_band' => $validated['branch_band'],
            'pain_point' => $validated['pain_point'],
            'status' => RegistrationWhitelistEntry::STATUS_PENDING,
        ]);

        return $this->genericSuccessResponse();
    }

    private function genericSuccessResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Thank you. If your application is approved, we will email you with a link to continue registration.',
        ]);
    }
}
