<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Support\BranchSubdomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class ProfileController extends Controller
{
    /**
     * GET /v1/auth/profile
     *
     * Returns the authenticated user's full profile including phone.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing(['role', 'tenant', 'branch']);

        return response()->json([
            'data' => $this->payload($user),
        ]);
    }

    /**
     * PATCH /v1/auth/profile
     *
     * Updates name and/or phone for the authenticated user.
     * Email changes are not allowed here — they require a verification flow.
     */
    public function update(Request $request): JsonResponse
    {
        $rules = [
            'name'      => ['sometimes', 'required', 'string', 'max:255'],
            'phone'     => ['sometimes', 'nullable', 'string', 'max:30'],
        ];
        $available = $this->availableProfileColumns();
        if ($available['job_title']) {
            $rules['job_title'] = ['sometimes', 'nullable', 'string', 'max:100'];
        }
        if ($available['bio']) {
            $rules['bio'] = ['sometimes', 'nullable', 'string', 'max:500'];
        }
        if ($available['location']) {
            $rules['location'] = ['sometimes', 'nullable', 'string', 'max:150'];
        }
        $validated = $request->validate($rules);

        $user = $request->user();
        $user->update($validated);

        $user->loadMissing(['role', 'tenant', 'branch']);

        return response()->json([
            'message' => 'Profile updated successfully.',
            'data'    => $this->payload($user),
        ]);
    }

    private function payload(\App\Models\User $user): array
    {
        $available = $this->availableProfileColumns();

        return [
            'id'                => $user->id,
            'name'              => $user->name,
            'job_title'         => $available['job_title'] ? $user->job_title : null,
            'bio'               => $available['bio'] ? $user->bio : null,
            'location'          => $available['location'] ? $user->location : null,
            'email'             => $user->email,
            'phone'             => $user->phone,
            'role'              => $user->role?->name,
            'role_display'      => $user->role?->display_name,
            'tenant_id'         => $user->tenant_id,
            'tenant_name'       => $user->tenant?->name,
            'tenant_subdomain'  => $user->tenant?->subdomain,
            'branch_subdomain'  => $user->branch
                ? (string) ($user->branch->storefront_slug ?: BranchSubdomain::fromBranch($user->branch))
                : null,
            'branch_id'         => $user->branch_id,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'is_active'         => (bool) $user->is_active,
            'created_at'        => $user->created_at?->toIso8601String(),
            'permissions'       => $user->resolvedPermissions(),
        ];
    }

    private function availableProfileColumns(): array
    {
        static $columns;
        if ($columns !== null) {
            return $columns;
        }

        $columns = [
            'job_title' => Schema::hasColumn('users', 'job_title'),
            'bio' => Schema::hasColumn('users', 'bio'),
            'location' => Schema::hasColumn('users', 'location'),
        ];

        return $columns;
    }
}
