<?php

use App\Console\Commands\SendRenewalReminders;
use App\Http\Middleware\AuditUserActions;
use App\Http\Middleware\CacheSanctumUser;
use App\Http\Middleware\CheckAuthSecurity;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckPlanFeature;
use App\Http\Middleware\EnforceSubscription;
use App\Http\Middleware\EnforceTenantSubdomain;
use App\Http\Middleware\IdempotencyMiddleware;
use App\Http\Middleware\RequireAdminPermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ValidateBranchAccess;
use Fruitcake\Cors\CorsService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind TLS-terminating reverse proxy / CDN — honor X-Forwarded-* (set TRUSTED_PROXIES in .env).
        $trusted = env('TRUSTED_PROXIES');
        if ($trusted === '*') {
            $middleware->trustProxies(at: '*');
        } elseif (is_string($trusted) && $trusted !== '') {
            $middleware->trustProxies(at: array_values(array_filter(array_map('trim', explode(',', $trusted)))));
        }

        // Security headers on every response (HSTS, CSP, X-Frame-Options, etc.).
        $middleware->prepend(SecurityHeaders::class);

        // Run CORS globally so OPTIONS preflight and error responses still get headers (SPA on :5173).
        $middleware->prepend(HandleCors::class);

        // Cache Sanctum token→user mapping to avoid DB lookup on every authenticated request.
        $middleware->appendToGroup('api', CacheSanctumUser::class);

        // Enforce authenticated users stay on their tenant subdomain (multi-tenant SaaS).
        $middleware->appendToGroup('api', EnforceTenantSubdomain::class);

        // Idempotency cache for offline-first clients. Replays cached responses for
        // mutating requests carrying a repeated Idempotency-Key (header preferred,
        // body `idempotency_key` legacy fallback). Tenant-scoped, 48h TTL.
        $middleware->appendToGroup('api', IdempotencyMiddleware::class);

        // Named route middleware for permission checks: ->middleware('permission:orders.create')
        // and auth security checks (is_active, single-session, inactivity timeout).
        $middleware->alias([
            'permission' => CheckPermission::class,
            'auth.security' => CheckAuthSecurity::class,
            'subscription' => EnforceSubscription::class,
            'plan.feature' => CheckPlanFeature::class,
            'branch.access' => ValidateBranchAccess::class,
            'audit.user' => AuditUserActions::class,
            'admin.permission' => RequireAdminPermission::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command(SendRenewalReminders::class)->dailyAt('08:00');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Force JSON 401 for unauthenticated API requests regardless of Accept header.
        // Without this, missing Accept: application/json causes Sanctum to redirect to
        // a non-existent login route, producing a 500 instead of a clean 401.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        });

        // HandleCors only wraps successful pipeline responses; add the same headers to API exception HTML/JSON
        // so the browser does not hide the real status behind a misleading CORS error.
        $exceptions->respond(function (SymfonyResponse $response, Throwable $e, Request $request): SymfonyResponse {
            if (! $request->is('api/*')) {
                return $response;
            }

            $cors = app(CorsService::class);
            $cors->setOptions(config('cors', []));

            return $cors->addActualRequestHeaders($response, $request);
        });
    })->create();
