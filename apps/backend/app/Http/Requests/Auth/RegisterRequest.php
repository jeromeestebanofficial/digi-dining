<?php

namespace App\Http\Requests\Auth;

use App\Models\RegistrationWhitelistEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $legacyToNew = [
            'address' => 'hq_address',
            'city' => 'hq_city',
            'country' => 'hq_country',
            'latitude' => 'hq_latitude',
            'longitude' => 'hq_longitude',
            'location_notes' => 'hq_location_notes',
            'timezone' => 'hq_timezone',
            'currency' => 'base_currency',
        ];
        $fallback = [];
        foreach ($legacyToNew as $legacy => $next) {
            if (! $this->has($next) && $this->has($legacy)) {
                $fallback[$next] = $this->input($legacy);
            }
        }
        if (! $this->has('branch_same_as_business')) {
            $fallback['branch_same_as_business'] = true;
        }
        if (! $this->has('branch_country') && isset($fallback['hq_country'])) {
            $fallback['branch_country'] = $fallback['hq_country'];
        }
        if (! $this->has('branch_city') && isset($fallback['hq_city'])) {
            $fallback['branch_city'] = $fallback['hq_city'];
        }
        if (! $this->has('branch_address') && isset($fallback['hq_address'])) {
            $fallback['branch_address'] = $fallback['hq_address'];
        }
        if (! $this->has('branch_latitude') && isset($fallback['hq_latitude'])) {
            $fallback['branch_latitude'] = $fallback['hq_latitude'];
        }
        if (! $this->has('branch_longitude') && isset($fallback['hq_longitude'])) {
            $fallback['branch_longitude'] = $fallback['hq_longitude'];
        }
        if (! $this->has('branch_location_notes') && isset($fallback['hq_location_notes'])) {
            $fallback['branch_location_notes'] = $fallback['hq_location_notes'];
        }
        if (! $this->has('branch_timezone') && isset($fallback['hq_timezone'])) {
            $fallback['branch_timezone'] = $fallback['hq_timezone'];
        }
        if (! empty($fallback)) {
            $this->merge($fallback);
        }

        foreach (['hq_country', 'branch_country'] as $key) {
            if ($this->has($key)) {
                $this->merge([$key => strtoupper((string) $this->input($key))]);
            }
        }
        foreach (['base_currency'] as $key) {
            if ($this->has($key)) {
                $this->merge([$key => strtoupper((string) $this->input($key))]);
            }
        }

        foreach (['phone', 'branch_phone', 'branch_email'] as $key) {
            if (! $this->has($key)) {
                continue;
            }
            $raw = $this->input($key);
            if (! is_string($raw)) {
                continue;
            }
            $trim = trim($raw);
            $this->merge([$key => $trim === '' ? null : $trim]);
        }

        if ($this->has('invite_token') && is_string($this->input('invite_token'))) {
            $this->merge(['invite_token' => trim((string) $this->input('invite_token'))]);
        }
    }

    public function rules(): array
    {
        $rules = [
            'full_name'     => ['required', 'string', 'min:2', 'max:255'],
            'email'          => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'verified_token' => ['required', 'string', function ($attr, $value, $fail) {
                $email    = strtolower(trim($this->input('email', '')));
                $expected = Cache::get("otp_verified:{$email}");
                if (!$expected || !hash_equals($expected, $value)) {
                    $fail('Email has not been verified. Please complete email verification first.');
                }
            }],
            'password'      => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            'business_name' => ['required', 'string', 'min:2', 'max:255'],
            'branch_name'   => ['required', 'string', 'min:2', 'max:255'],
            'branch_same_as_business' => ['required', 'boolean'],
            'hq_address'       => ['required', 'string', 'min:3', 'max:500'],
            'hq_city'          => ['required', 'string', 'max:100'],
            'hq_state'         => ['nullable', 'string', 'max:100'],
            'hq_country'       => ['required', 'string', 'size:2'],
            'hq_latitude'      => ['required', 'numeric', 'between:-90,90'],
            'hq_longitude'     => ['required', 'numeric', 'between:-180,180'],
            'hq_location_notes'=> ['nullable', 'string', 'max:500'],
            'subdomain'     => [
                'required',
                'string',
                'min:3',
                'max:50',
                'regex:/^[a-z0-9\-]+$/',
                'unique:tenants,subdomain',
            ],
            'hq_timezone'      => ['required', 'string', 'max:64'],
            'base_currency'      => ['required', 'string', 'size:3', Rule::in(config('currency.supported', []))],
            'branch_address'       => ['required_if:branch_same_as_business,false', 'nullable', 'string', 'min:3', 'max:500'],
            'branch_city'          => ['required_if:branch_same_as_business,false', 'nullable', 'string', 'max:100'],
            'branch_state'         => ['nullable', 'string', 'max:100'],
            'branch_country'       => ['required_if:branch_same_as_business,false', 'nullable', 'string', 'size:2'],
            'branch_latitude'      => ['required_if:branch_same_as_business,false', 'nullable', 'numeric', 'between:-90,90'],
            'branch_longitude'     => ['required_if:branch_same_as_business,false', 'nullable', 'numeric', 'between:-180,180'],
            'branch_location_notes'=> ['nullable', 'string', 'max:500'],
            'branch_timezone'      => ['required_if:branch_same_as_business,false', 'nullable', 'string', 'max:64'],
            'phone'         => ['nullable', 'string', 'max:30'],
            'branch_phone'  => ['nullable', 'string', 'max:30'],
            'branch_email'  => ['nullable', 'email:rfc', 'max:255'],
            'agree_terms'   => ['required', 'accepted'],
        ];

        if (RegistrationWhitelistEntry::registrationWhitelistRequired()) {
            $rules['invite_token'] = ['required', 'string', 'min:32', 'max:128'];
            $rules['email'][] = function (string $attribute, mixed $value, \Closure $fail): void {
                $err = RegistrationWhitelistEntry::whitelistInviteRequestError(
                    is_string($value) ? $value : '',
                    (string) $this->input('invite_token', '')
                );
                if ($err !== null) {
                    $fail($err);
                }
            };
        }

        if (config('digidining.subscription_billing_enabled')) {
            $rules['plan_id']       = ['required', 'integer', 'exists:plans,id'];
            $rules['billing_cycle'] = ['required', 'in:monthly,yearly'];
            $rules['payment_token'] = ['required', 'string', function ($attr, $value, $fail) {
                $payment = Cache::get("payment_verified:{$value}");
                $planId = (int) $this->input('plan_id', 0);
                $billingCycle = (string) $this->input('billing_cycle', 'monthly');
                $email = strtolower(trim((string) $this->input('email', '')));
                if (!$payment) {
                    $fail('Payment verification is required.');
                    return;
                }
                if (((int) ($payment['plan_id'] ?? 0)) !== $planId) {
                    $fail('Selected plan does not match verified payment.');
                    return;
                }
                if (!empty($payment['email']) && $payment['email'] !== $email) {
                    $fail('Payment email does not match registration email.');
                    return;
                }
                if (($payment['billing_cycle'] ?? '') !== $billingCycle) {
                    $fail('Selected billing cycle does not match verified payment.');
                }
            }];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'subdomain.regex'  => 'Subdomain may only contain lowercase letters, numbers, and hyphens.',
            'subdomain.unique' => 'This subdomain is already taken. Please choose another.',
            'agree_terms.accepted' => 'You must agree to the Terms of Service.',
            'email.unique'     => 'An account with this email already exists.',
            'base_currency.in' => 'Please select a valid ISO currency from the available list.',
            'base_currency.size' => 'Base currency must be a valid 3-letter ISO code.',
        ];
    }
}
