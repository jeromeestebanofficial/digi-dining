<?php

namespace App\Http\Requests\Branch;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBranchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $branchId = $this->route('id');

        return [
            'name'            => ['sometimes', 'string', 'min:2', 'max:255'],
            'storefront_slug' => [
                'sometimes',
                'nullable',
                'string',
                'min:2',
                'max:63',
                'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/',
                'unique:branches,storefront_slug,' . $branchId,
            ],
            'address'         => ['sometimes', 'string', 'max:1000'],
            'city'            => ['sometimes', 'string', 'max:100'],
            'country'         => ['sometimes', 'string', 'size:2'],
            'latitude'        => ['sometimes', 'numeric', 'between:-90,90'],
            'longitude'       => ['sometimes', 'numeric', 'between:-180,180'],
            'location_notes'  => ['nullable', 'string', 'max:500'],
            'timezone'        => ['sometimes', 'string', 'max:64'],
            'currency'                => ['sometimes', 'string', 'size:3'],
            'exchange_rate_strategy'  => ['sometimes', 'string', 'in:per_transaction,daily_snapshot'],
            'phone'                   => ['nullable', 'string', 'max:30'],
            'email'           => ['nullable', 'email:rfc', 'max:255'],
            'is_active'       => ['nullable', 'boolean'],
            'operating_hours' => ['nullable', 'array'],
        ];
    }
}
