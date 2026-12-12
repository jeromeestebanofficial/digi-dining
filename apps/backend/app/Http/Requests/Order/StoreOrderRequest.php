<?php

namespace App\Http\Requests\Order;

use App\Support\Validation\TenantBranchRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreOrderRequest extends FormRequest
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
            'client_uuid' => ['nullable', 'string', 'uuid'],
            'type' => ['required', 'in:dine_in,takeout'],
            'table_id' => ['nullable', 'string', 'size:36'],
            'note' => ['nullable', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['required', 'string', 'size:36'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:255'],
            'items.*.variant_id' => ['nullable', 'string', 'size:36'],
            'items.*.modifier_ids' => ['nullable', 'array'],
            'items.*.modifier_ids.*' => ['string', 'size:36'],
            'items.*.note' => ['nullable', 'string', 'max:2000'],
            'discount_code' => ['nullable', 'string', 'max:100'],
            'manual_discount' => ['nullable', 'array'],
            'manual_discount.type' => ['required_with:manual_discount', 'in:percentage,fixed,manual'],
            'manual_discount.value' => ['required_with:manual_discount', 'numeric', 'min:0'],
        ];
    }
}
