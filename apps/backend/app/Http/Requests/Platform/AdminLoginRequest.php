<?php

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;

class AdminLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email'     => ['required', 'email:rfc', 'max:255'],
            'password'  => ['required', 'string', 'max:255'],
            'totp_code' => ['nullable', 'string', 'digits:6'],
        ];
    }

    public function withValidator($validator): void
    {
        $allowedDomain = (string) config('platform.admin_email_domain', '@digidining.com');

        $validator->after(function ($v) use ($allowedDomain) {
            $email = strtolower(trim((string) $this->input('email', '')));
            if ($email && ! str_ends_with($email, $allowedDomain)) {
                $v->errors()->add(
                    'email',
                    "Only {$allowedDomain} accounts may access the platform.",
                );
            }
        });
    }
}
