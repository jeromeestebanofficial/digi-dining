<?php

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;

class StartImpersonationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = $this->user();
        $admin?->loadMissing('roles.permissions');

        return $admin?->hasPermission('platform.impersonation.start') ?? false;
    }

    public function rules(): array
    {
        return [
            'target_user_id' => ['required', 'integer', 'exists:users,id'],
            'reason'         => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
