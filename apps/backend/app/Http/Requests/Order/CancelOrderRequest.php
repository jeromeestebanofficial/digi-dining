<?php

namespace App\Http\Requests\Order;

use App\Support\Validation\TenantBranchRules;
use Illuminate\Foundation\Http\FormRequest;

class CancelOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => TenantBranchRules::branchId($this->user()),
            'reason' => ['required', 'string', 'min:1', 'max:2000'],
            'pin' => ['required', 'string', 'digits:6'],
            'mark_as_wasted' => ['required', 'boolean'],
        ];
    }
}
