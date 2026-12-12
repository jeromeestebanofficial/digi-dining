<?php

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;

class OverrideSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status'               => ['nullable', 'in:trialing,active,past_due,canceled,paused,incomplete'],
            'plan_id'              => ['nullable', 'integer', 'exists:plans,id'],
            'current_period_end'   => ['nullable', 'date'],
            'grace_period_ends_at' => ['nullable', 'date'],
            'trial_ends_at'        => ['nullable', 'date'],
            'cancel_at_period_end' => ['nullable', 'boolean'],
            'reason'               => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
