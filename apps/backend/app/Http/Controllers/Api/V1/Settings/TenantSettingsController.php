<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchSettings;
use App\Models\Tenant;
use App\Models\TenantSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Validation\Rule;

class TenantSettingsController extends Controller
{
    private const STRIPE_SECRET_KEY = 'stripe_secret_key';
    private const STRIPE_PUBLISHABLE_KEY = 'stripe_publishable_key';
    private const CARD_ENABLED_KEY = 'guest_payment_enable_card';

    private function maskSensitiveKeys(array $settings): array
    {
        // Mask secret key — never return the value
        $secretStored = array_key_exists(self::STRIPE_SECRET_KEY, $settings)
            && ! empty((string) $settings[self::STRIPE_SECRET_KEY]);
        $settings[self::STRIPE_SECRET_KEY] = '';
        $settings['stripe_secret_key_configured'] = $secretStored ? 'true' : 'false';

        // Mask publishable key — return only last 4 characters
        $publishable = $settings[self::STRIPE_PUBLISHABLE_KEY] ?? '';
        $publishableStored = is_string($publishable) && trim($publishable) !== '';
        $settings['stripe_publishable_key_last4'] = $publishableStored ? substr(trim($publishable), -4) : '';
        $settings['stripe_publishable_key_configured'] = $publishableStored ? 'true' : 'false';
        $settings[self::STRIPE_PUBLISHABLE_KEY] = '';

        return $settings;
    }

    private function withTenantProfileFallbacks(Tenant $tenant, array $settings): array
    {
        $firstBranch = Branch::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('created_at')
            ->first();

        $firstBranchState = null;
        if ($firstBranch) {
            $firstBranchState = BranchSettings::query()
                ->where('branch_id', $firstBranch->id)
                ->where('key', 'profile_state')
                ->value('value');
        }

        $settings['business_name'] = (string) ($tenant->name ?? '');
        $settings['default_currency'] = (string) ($tenant->currency ?? '');
        $settings['default_timezone'] = (string) ($tenant->timezone ?? '');
        // Country must come from canonical tenant row so frontend can hydrate
        // dependent state/city dropdowns consistently.
        $settings['hq_country'] = (string) ($tenant->country ?? $firstBranch?->country ?? '');
        $settings['hq_timezone'] = (string) ($settings['hq_timezone'] ?? $tenant->timezone ?? $firstBranch?->timezone ?? '');
        $settings['hq_city'] = (string) ($settings['hq_city'] ?? $firstBranch?->city ?? '');
        $settings['hq_state'] = (string) ($settings['hq_state'] ?? $firstBranchState ?? '');
        $settings['support_email'] = (string) ($settings['support_email'] ?? $tenant->email ?? '');

        return $settings;
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $tenant = Tenant::query()->findOrFail($tenantId);

        $settings = TenantSettings::where('tenant_id', $tenantId)
            ->get()
            ->pluck('value', 'key')
            ->toArray();

        $settings = $this->withTenantProfileFallbacks($tenant, $settings);

        $settings = $this->maskSensitiveKeys($settings);

        return response()->json(['data' => $settings]);
    }

    public function update(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'settings'   => 'required|array',
            'settings.*' => 'nullable|string|max:2000',
        ]);

        $incomingSettings = $data['settings'];
        $tenant = Tenant::query()->findOrFail($tenantId);
        $existing = TenantSettings::where('tenant_id', $tenantId)
            ->get()
            ->pluck('value', 'key')
            ->toArray();

        $cardEnabled = ($incomingSettings[self::CARD_ENABLED_KEY] ?? $existing[self::CARD_ENABLED_KEY] ?? 'false') === 'true';
        if ($cardEnabled) {
            $publishable = trim((string) ($incomingSettings[self::STRIPE_PUBLISHABLE_KEY] ?? $existing[self::STRIPE_PUBLISHABLE_KEY] ?? ''));
            $secretRaw = trim((string) ($incomingSettings[self::STRIPE_SECRET_KEY] ?? ''));

            $hasStoredSecret = false;
            $storedSecret = $existing[self::STRIPE_SECRET_KEY] ?? '';
            if (is_string($storedSecret) && $storedSecret !== '') {
                try {
                    $decrypted = Crypt::decryptString($storedSecret);
                    $hasStoredSecret = trim($decrypted) !== '';
                } catch (DecryptException) {
                    // Backward compatibility: treat legacy plaintext as present.
                    $hasStoredSecret = trim($storedSecret) !== '';
                }
            }

            if ($publishable === '' || ($secretRaw === '' && ! $hasStoredSecret)) {
                return response()->json([
                    'message' => 'Stripe publishable and secret keys are required when card payment is enabled.',
                    'errors' => [
                        'settings' => ['Stripe publishable and secret keys are required when card payment is enabled.'],
                    ],
                ], 422);
            }
        }

        $tenantPatch = [];
        if (array_key_exists('business_name', $incomingSettings)) {
            $name = trim((string) ($incomingSettings['business_name'] ?? ''));
            if ($name !== '') {
                $tenantPatch['name'] = $name;
            }
            unset($incomingSettings['business_name']);
        }
        if (array_key_exists('default_currency', $incomingSettings)) {
            $ccy = strtoupper(trim((string) ($incomingSettings['default_currency'] ?? '')));
            if ($ccy !== '') {
                $tenantPatch['currency'] = $ccy;
            }
            unset($incomingSettings['default_currency']);
        }
        if (array_key_exists('default_timezone', $incomingSettings)) {
            $tz = trim((string) ($incomingSettings['default_timezone'] ?? ''));
            if ($tz !== '') {
                $tenantPatch['timezone'] = $tz;
                $incomingSettings['hq_timezone'] = $tz;
            }
            unset($incomingSettings['default_timezone']);
        }
        if (array_key_exists('hq_timezone', $incomingSettings) && !array_key_exists('timezone', $tenantPatch)) {
            $tz = trim((string) ($incomingSettings['hq_timezone'] ?? ''));
            if ($tz !== '') {
                $tenantPatch['timezone'] = $tz;
            }
        }
        if (array_key_exists('hq_country', $incomingSettings)) {
            $country = strtoupper(trim((string) ($incomingSettings['hq_country'] ?? '')));
            if ($country !== '') {
                $tenantPatch['country'] = $country;
            }
            $incomingSettings['hq_country'] = $country;
        }
        if (array_key_exists('support_email', $incomingSettings)) {
            $supportEmail = trim((string) ($incomingSettings['support_email'] ?? ''));
            if ($supportEmail !== '') {
                $tenantPatch['email'] = $supportEmail;
            }
        }

        if (!empty($tenantPatch)) {
            $tenant->fill($tenantPatch)->save();
        }

        foreach ($incomingSettings as $key => $value) {
            if ($key === self::STRIPE_SECRET_KEY) {
                $raw = trim((string) ($value ?? ''));
                if ($raw === '') {
                    continue;
                }
                TenantSettings::updateOrCreate(
                    ['tenant_id' => $tenantId, 'key' => $key],
                    ['value' => Crypt::encryptString($raw)]
                );
                continue;
            }
            if ($key === self::STRIPE_PUBLISHABLE_KEY) {
                $raw = trim((string) ($value ?? ''));
                if ($raw === '') {
                    continue;
                }
                TenantSettings::updateOrCreate(
                    ['tenant_id' => $tenantId, 'key' => $key],
                    ['value' => $raw]
                );
                continue;
            }
            if ($value === null || $value === '') {
                TenantSettings::where('tenant_id', $tenantId)->where('key', $key)->delete();
            } else {
                TenantSettings::updateOrCreate(
                    ['tenant_id' => $tenantId, 'key' => $key],
                    ['value' => (string) $value]
                );
            }
        }

        $settings = TenantSettings::where('tenant_id', $tenantId)
            ->get()
            ->pluck('value', 'key')
            ->toArray();

        $tenant->refresh();
        $settings = $this->withTenantProfileFallbacks($tenant, $settings);

        $settings = $this->maskSensitiveKeys($settings);

        return response()->json(['data' => $settings, 'message' => 'Tenant settings updated.']);
    }

    /**
     * GET /v1/tenant-settings/base-currency
     *
     * Returns the tenant's system base currency used for cross-branch aggregation.
     */
    public function getBaseCurrency(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $tenant = Tenant::query()->findOrFail($tenantId);
        $base = strtoupper((string) ($tenant->base_currency ?? $tenant->currency ?? 'SGD'));

        return response()->json(['base_currency' => $base]);
    }

    /**
     * PATCH /v1/tenant-settings/base-currency
     *
     * Update the system base currency. All future orders will use this as the
     * normalisation target. Historical orders are NOT recomputed.
     */
    public function updateBaseCurrency(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate(
            [
                'base_currency' => ['required', 'string', 'size:3', Rule::in(config('currency.supported', []))],
            ],
            [
                'base_currency.in' => 'Please select a valid ISO currency from the available list.',
                'base_currency.size' => 'Base currency must be a valid 3-letter ISO code.',
            ]
        );

        $base = strtoupper($validated['base_currency']);

        Tenant::where('id', $tenantId)->update(['base_currency' => $base]);

        return response()->json([
            'message'       => 'System base currency updated.',
            'base_currency' => $base,
        ]);
    }
}
