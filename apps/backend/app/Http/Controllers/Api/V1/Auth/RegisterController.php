<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\RegistrationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class RegisterController extends Controller
{
    private const MSG_EMAIL_EXISTS = 'An account with this email already exists.';

    public function __construct(private readonly RegistrationService $registrationService) {}

    /**
     * POST /api/v1/auth/register
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        try {
            $result = $this->registrationService->register($request->validated());

            return response()->json([
                'message' => 'Registration successful. Please check your email to verify your account.',
                'token' => $result['token'],
                'user' => $result['user'],
            ], 201);

        } catch (ValidationException $e) {
            throw $e;
        } catch (QueryException $e) {
            if ($this->isDuplicateUserEmailConstraint($e)) {
                return response()->json([
                    'message' => self::MSG_EMAIL_EXISTS,
                    'errors' => ['email' => [self::MSG_EMAIL_EXISTS]],
                ], 422);
            }
            report($e);

            return response()->json([
                'message' => 'Registration failed. Please try again.',
            ], 500);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Registration failed. Please try again.',
            ], 500);
        }
    }

    private function isDuplicateUserEmailConstraint(QueryException $e): bool
    {
        $message = $e->getMessage();
        $code = $e->errorInfo[1] ?? null;

        if ($code === 1062) {
            return str_contains($message, 'users_email_unique')
                || str_contains($message, 'idx_users_tenant_email');
        }

        if ($code === 19 || str_contains($message, 'UNIQUE constraint failed')) {
            return str_contains($message, 'users') && str_contains($message, 'email');
        }

        return false;
    }

    /**
     * GET /api/v1/auth/registration-config
     */
    public function registrationConfig(): JsonResponse
    {
        $billingEnabled = (bool) config('digidining.subscription_billing_enabled');
        $defaultPlanId = null;

        if (! $billingEnabled) {
            $plan = Plan::where('slug', config('digidining.subscription_default_plan_slug'))->first();
            $defaultPlanId = $plan?->id;
        }

        return response()->json([
            'subscription_billing_enabled' => $billingEnabled,
            'default_plan_id' => $defaultPlanId,
            'registration_whitelist_enabled' => (bool) config('digidining.registration_whitelist_enabled'),
        ]);
    }

    /**
     * GET /api/v1/auth/check-subdomain?slug={slug}
     */
    public function checkSubdomain(Request $request): JsonResponse
    {
        $slug = strtolower(trim($request->query('slug', '')));

        if (! preg_match('/^[a-z0-9\-]{3,50}$/', $slug)) {
            return response()->json([
                'available' => false,
                'message' => 'Invalid subdomain format.',
            ]);
        }

        $taken = Tenant::where('subdomain', $slug)
            ->orWhere('slug', $slug)
            ->exists();

        return response()->json([
            'available' => ! $taken,
            'message' => $taken ? 'This subdomain is already taken.' : 'Subdomain is available.',
        ]);
    }
}
