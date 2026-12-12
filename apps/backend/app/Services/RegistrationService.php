<?php

namespace App\Services;

use App\Mail\EmailVerificationMail;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\EmailVerificationToken;
use App\Models\Plan;
use App\Models\RegistrationWhitelistEntry;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class RegistrationService
{
    /**
     * Run the full registration transaction.
     *
     * Optimized query count:
     *  1. SELECT plan (1)
     *  2. Cache::get payment (0 DB if Redis, 1 if database)
     *  3. INSERT tenant (1)
     *  4. INSERT roles x3 — batched into single query (1)
     *  5. INSERT branch (1)
     *  6. INSERT user (1)
     *  7. INSERT subscription (1)
     *  8. INSERT email_verification_token (1)
     *  9. INSERT personal_access_tokens (Sanctum token) (1)
     * 10. Queue email (0 — async)
     * 11. Cache::forget x2 (0 DB if Redis)
     * Total: ~8-9 queries (down from ~14)
     */
    public function register(array $data): array
    {
        // Resolve plan + payment BEFORE the transaction to avoid holding the lock.
        $billingEnabled = config('digidining.subscription_billing_enabled');

        if ($billingEnabled) {
            $plan = Plan::findOrFail($data['plan_id']);
            $payment = Cache::get("payment_verified:{$data['payment_token']}");
        } else {
            $plan = Plan::where('slug', config('digidining.subscription_default_plan_slug'))->firstOrFail();
            $payment = null;
        }

        return DB::transaction(function () use ($data, $plan, $payment, $billingEnabled) {
            $whitelistEntry = null;
            if (RegistrationWhitelistEntry::registrationWhitelistRequired()) {
                $plain = (string) ($data['invite_token'] ?? '');
                $hash = RegistrationWhitelistEntry::hashInviteToken($plain);
                $emailKey = strtolower(trim((string) ($data['email'] ?? '')));
                $whitelistEntry = RegistrationWhitelistEntry::query()
                    ->where('email', $emailKey)
                    ->where('invite_token_hash', $hash)
                    ->lockForUpdate()
                    ->first();

                if (! $whitelistEntry || $whitelistEntry->status !== RegistrationWhitelistEntry::STATUS_APPROVED) {
                    throw ValidationException::withMessages([
                        'invite_token' => ['Invalid or expired registration invitation for this email.'],
                    ]);
                }
                if ($whitelistEntry->used_at !== null) {
                    throw ValidationException::withMessages([
                        'invite_token' => ['This invitation has already been used.'],
                    ]);
                }
                if ($whitelistEntry->invite_expires_at === null || $whitelistEntry->invite_expires_at->isPast()) {
                    throw ValidationException::withMessages([
                        'invite_token' => ['This invitation has expired.'],
                    ]);
                }
            }

            $hqCountry = strtoupper((string) ($data['hq_country'] ?? ''));
            $hqTimezone = (string) ($data['hq_timezone'] ?? '');
            $baseCurrency = strtoupper((string) ($data['base_currency'] ?? ''));
            $branchSameAsBusiness = (bool) ($data['branch_same_as_business'] ?? false);

            $branchCountry = $branchSameAsBusiness
                ? $hqCountry
                : strtoupper((string) ($data['branch_country'] ?? ''));
            $branchCity = $branchSameAsBusiness
                ? (string) ($data['hq_city'] ?? '')
                : (string) ($data['branch_city'] ?? '');
            $branchAddress = $branchSameAsBusiness
                ? (string) ($data['hq_address'] ?? '')
                : (string) ($data['branch_address'] ?? '');
            $branchLatitude = $branchSameAsBusiness
                ? ($data['hq_latitude'] ?? null)
                : ($data['branch_latitude'] ?? null);
            $branchLongitude = $branchSameAsBusiness
                ? ($data['hq_longitude'] ?? null)
                : ($data['branch_longitude'] ?? null);
            $branchLocationNotes = $branchSameAsBusiness
                ? ($data['hq_location_notes'] ?? null)
                : ($data['branch_location_notes'] ?? null);
            $branchTimezone = $branchSameAsBusiness
                ? $hqTimezone
                : (string) ($data['branch_timezone'] ?? '');

            $ownerRoleId = Uuid::uuid4()->toString();

            // 1. Create tenant (let Eloquent generate the UUID so FK constraints are satisfied)
            $tenant = Tenant::create([
                'name'     => $data['business_name'],
                'slug'     => $this->generateSlug($data['business_name']),
                'subdomain'=> $data['subdomain'],
                'email'    => $data['email'],
                'phone'    => $data['phone'] ?? null,
                'country'  => $hqCountry,
                'timezone' => $hqTimezone,
                'currency' => $baseCurrency,
                'base_currency' => $baseCurrency,
                'is_active'=> true,
            ]);

            $tenantId = $tenant->id;

            $now = now();
            TenantSettings::query()->insert([
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'key' => 'hq_country',
                    'value' => $hqCountry,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'key' => 'hq_state',
                    'value' => (string) ($data['hq_state'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'key' => 'hq_city',
                    'value' => (string) ($data['hq_city'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'key' => 'hq_address',
                    'value' => (string) ($data['hq_address'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'key' => 'hq_latitude',
                    'value' => (string) ($data['hq_latitude'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'key' => 'hq_longitude',
                    'value' => (string) ($data['hq_longitude'] ?? ''),
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'key' => 'hq_timezone',
                    'value' => $hqTimezone,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);

            // 2. Bulk-insert 3 system roles in a single query (was 3 separate INSERTs).
            DB::table('roles')->insert([
                [
                    'id' => $ownerRoleId,
                    'tenant_id' => $tenantId,
                    'name' => 'owner',
                    'display_name' => 'Business Owner',
                    'is_system' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'name' => 'manager',
                    'display_name' => 'Manager',
                    'is_system' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => Uuid::uuid4()->toString(),
                    'tenant_id' => $tenantId,
                    'name' => 'staff',
                    'display_name' => 'Staff',
                    'is_system' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);

            // 2b. Seed role → permission mappings (single bulk INSERT).
            (new RolePermissionService())->seedForTenant($tenantId);

            // 3. Create first branch
            $branch = Branch::create([
                'id'        => Uuid::uuid4()->toString(),
                'tenant_id' => $tenantId,
                'name'      => $data['branch_name'],
                'address'   => $branchAddress,
                'city'      => $branchCity,
                'country'   => $branchCountry,
                'latitude'  => $branchLatitude,
                'longitude' => $branchLongitude,
                'location_notes' => $branchLocationNotes,
                'timezone'  => $branchTimezone,
                'currency'  => $baseCurrency,
                'phone'     => $data['branch_phone'] ?? null,
                'email'     => $data['branch_email'] ?? null,
                'is_active' => true,
            ]);

            // 4. Create owner user
            $user = User::create([
                'name'      => $data['full_name'],
                'email'     => $data['email'],
                'password'  => $data['password'],
                'phone'     => $data['phone'] ?? null,
                'tenant_id' => $tenantId,
                'branch_id' => null,
                'role_id'   => $ownerRoleId,
                'is_active' => true,
            ]);

            // 5. Create subscription
            Subscription::create([
                'id'             => Uuid::uuid4()->toString(),
                'tenant_id'      => $tenantId,
                'plan_id'        => $plan->id,
                'stripe_customer_id' => $payment['stripe_customer_id'] ?? null,
                'stripe_subscription_id' => $payment['stripe_subscription_id'] ?? null,
                'status'         => 'active',
                'trial_ends_at'  => now()->addDays($plan->trial_days ?: 14),
                'current_period_start' => now(),
                'current_period_end' => ($payment['billing_cycle'] ?? 'monthly') === 'yearly'
                    ? now()->addYear()
                    : now()->addMonth(),
            ]);

            // 6. Create email verification token
            $verificationToken = EmailVerificationToken::create([
                'user_id'    => $user->id,
                'token'      => Str::random(64),
                'expires_at' => now()->addHours(48),
                'created_at' => now(),
            ]);

            // 7. Queue email (async — does not block the response)
            Mail::to($user->email)->queue(
                new EmailVerificationMail($user, $verificationToken->token)
            );

            // 8. Issue Sanctum token + record as the active session
            $newToken   = $user->createToken('auth_token');
            $apiToken   = $newToken->plainTextToken;
            $user->securityState()->create([
                'failed_login_attempts' => 0,
                'active_token_id'       => $newToken->accessToken->id,
            ]);

            // 9. Audit registration
            AuditLog::record('auth.registered', 'users', (string) $user->id, null, [
                'email'     => $user->email,
                'tenant_id' => (string) $tenantId,
                'role'      => 'owner',
            ]);

            // 10. Clean up cache
            Cache::forget("otp_verified:{$data['email']}");
            if ($billingEnabled && isset($data['payment_token'])) {
                Cache::forget("payment_verified:{$data['payment_token']}");
            }

            if ($whitelistEntry !== null) {
                $whitelistEntry->update(['used_at' => now()]);
            }

            return [
                'token' => $apiToken,
                'user'  => [
                    'id'                => $user->id,
                    'name'              => $user->name,
                    'email'             => $user->email,
                    'email_verified_at' => $user->email_verified_at,
                    'tenant_id'         => $tenantId,
                    'role'              => 'owner',
                ],
            ];
        });
    }

    private function generateSlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;

        // Single query to find existing slugs matching pattern, then pick the next.
        $existing = Tenant::where('slug', 'LIKE', "{$base}%")
            ->pluck('slug')
            ->toArray();

        if (!in_array($slug, $existing, true)) {
            return $slug;
        }

        $i = 1;
        while (in_array("{$base}-{$i}", $existing, true)) {
            $i++;
        }

        return "{$base}-{$i}";
    }
}
