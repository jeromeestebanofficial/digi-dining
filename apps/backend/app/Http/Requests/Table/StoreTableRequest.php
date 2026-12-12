<?php

namespace App\Http\Requests\Table;

use Illuminate\Foundation\Http\FormRequest;

class StoreTableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'      => ['required', 'string', 'max:100'],
            'capacity'  => ['nullable', 'integer', 'min:1', 'max:255'],
            'is_active' => ['boolean'],
            'branch_id' => ['nullable', 'string', 'exists:branches,id'],
        ];
    }
}
