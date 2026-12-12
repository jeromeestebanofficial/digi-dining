<?php

namespace App\Http\Requests\Storefront;

use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerOrderRequest extends FormRequest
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
            'qr_token'               => ['required', 'string'],
            'table_id'               => ['required', 'string', 'size:36'],
            'branch_id'              => ['required', 'string', 'size:36'],
            'type'                   => ['required', 'in:dine_in,takeout'],
            'note'                   => ['nullable', 'string', 'max:5000'],
            'idempotency_key'        => ['required', 'string', 'uuid'],
            'items'                  => ['required', 'array', 'min:1'],
            'items.*.menu_item_id'   => ['required', 'string', 'size:36'],
            'items.*.quantity'       => ['required', 'integer', 'min:1', 'max:255'],
            'items.*.variant_id'     => ['nullable', 'string', 'size:36'],
            'items.*.modifier_ids'   => ['nullable', 'array'],
            'items.*.modifier_ids.*' => ['string', 'size:36'],
            'items.*.note'           => ['nullable', 'string', 'max:2000'],
            'checkout_mode'          => ['required', 'in:counter_cash,stripe_card'],
        ];
    }
}
