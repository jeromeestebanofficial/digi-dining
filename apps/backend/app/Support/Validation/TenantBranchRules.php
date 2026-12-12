<?php

namespace App\Support\Validation;

use App\Models\User;
use Illuminate\Validation\Rule;

final class TenantBranchRules
{
    /**
     * POS/sync APIs: branch staff resolve from users.branch_id; owners must pass branch_id.
     *
     * @return array<int, mixed>
     */
    public static function branchId(?User $user): array
    {
        if ($user === null) {
            return ['sometimes', 'nullable', 'string', 'size:36'];
        }

        $tenantId = $user->tenant_id;

        return [
            Rule::requiredIf(static fn (): bool => $user->branch_id === null),
            'nullable',
            'string',
            'size:36',
            Rule::exists('branches', 'id')->where('tenant_id', $tenantId),
        ];
    }
}
