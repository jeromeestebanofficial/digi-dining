<?php

namespace App\Http\Controllers\Api\V1\Platform\RegistrationWhitelist;

use App\Http\Controllers\Controller;
use App\Mail\RegistrationWhitelistApprovedMail;
use App\Mail\RegistrationWhitelistRejectedMail;
use App\Models\RegistrationWhitelistEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class RegistrationWhitelistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,approved,rejected'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 25);
        $query = RegistrationWhitelistEntry::query()
            ->orderByDesc('created_at');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $paginator = $query->paginate($perPage);

        $data = collect($paginator->items())->map(fn (RegistrationWhitelistEntry $e) => [
            'id' => $e->id,
            'email' => $e->email,
            'job_title' => $e->job_title,
            'branch_band' => $e->branch_band,
            'pain_point' => $e->pain_point,
            'status' => $e->status,
            'invite_expires_at' => $e->invite_expires_at?->toIso8601String(),
            'invite_sent_at' => $e->invite_sent_at?->toIso8601String(),
            'used_at' => $e->used_at?->toIso8601String(),
            'reviewed_at' => $e->reviewed_at?->toIso8601String(),
            'reviewed_by_platform_admin_id' => $e->reviewed_by_platform_admin_id,
            'created_at' => $e->created_at->toIso8601String(),
            'updated_at' => $e->updated_at->toIso8601String(),
        ]);

        return response()->json([
            'data' => $data,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $entry = RegistrationWhitelistEntry::query()->findOrFail($id);

        if ($entry->used_at !== null) {
            return response()->json([
                'message' => 'This applicant has already completed registration.',
            ], 422);
        }

        $admin = $request->user('admin');
        $plain = RegistrationWhitelistEntry::generatePlainInviteToken();
        $hash = RegistrationWhitelistEntry::hashInviteToken($plain);
        $ttlDays = max(1, (int) config('digidining.registration_invite_ttl_days', 14));

        $entry->update([
            'status' => RegistrationWhitelistEntry::STATUS_APPROVED,
            'invite_token_hash' => $hash,
            'invite_expires_at' => now()->addDays($ttlDays),
            'invite_sent_at' => now(),
            'reviewed_at' => now(),
            'reviewed_by_platform_admin_id' => $admin->id,
        ]);

        $frontendBase = rtrim((string) config('services.tenant.frontend_url'), '/');
        $registrationUrl = $frontendBase.'/register?invite='.rawurlencode($plain);

        try {
            Mail::to($entry->email)->queue(new RegistrationWhitelistApprovedMail($registrationUrl));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Approved, but the approval email could not be queued. Check mail configuration.'], 500);
        }

        return response()->json([
            'message' => 'Applicant approved and invitation email sent.',
            'data' => [
                'id' => $entry->id,
                'status' => $entry->status,
                'invite_expires_at' => $entry->invite_expires_at?->toIso8601String(),
                'invite_sent_at' => $entry->invite_sent_at?->toIso8601String(),
            ],
        ]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $entry = RegistrationWhitelistEntry::query()->findOrFail($id);

        if ($entry->used_at !== null) {
            return response()->json([
                'message' => 'Cannot reject an applicant that has already registered.',
            ], 422);
        }

        $admin = $request->user('admin');

        $entry->update([
            'status' => RegistrationWhitelistEntry::STATUS_REJECTED,
            'invite_token_hash' => null,
            'invite_expires_at' => null,
            'invite_sent_at' => null,
            'reviewed_at' => now(),
            'reviewed_by_platform_admin_id' => $admin->id,
        ]);

        try {
            Mail::to($entry->email)->queue(new RegistrationWhitelistRejectedMail);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Rejected locally, but the rejection email could not be queued. Check mail configuration.'], 500);
        }

        return response()->json([
            'message' => 'Applicant rejected and notification email sent.',
            'data' => [
                'id' => $entry->id,
                'status' => $entry->status,
            ],
        ]);
    }
}
