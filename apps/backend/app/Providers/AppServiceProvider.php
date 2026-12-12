<?php

namespace App\Providers;

use App\Models\MenuItem;
use App\Models\User;
use App\Observers\MenuItemObserver;
use App\Observers\UserObserver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        User::observe(UserObserver::class);
        MenuItem::observe(MenuItemObserver::class);

        // Named rate limiters used by route middleware (throttle:api / throttle:api-write).
        // Both return Limit::none() for internal sync sub-requests so that a large offline
        // push batch (up to 50 ops × N calls) doesn't eat through a user's quota.
        // The 'sync_push_sub' attribute is set server-side by SyncController::buildSubRequest
        // and cannot be forged by external HTTP clients.
        RateLimiter::for('api', function (Request $request) {
            if ($request->attributes->get('sync_push_sub')) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by(optional($request->user())->id ?: $request->ip());
        });

        RateLimiter::for('api-write', function (Request $request) {
            if ($request->attributes->get('sync_push_sub')) {
                return Limit::none();
            }

            return Limit::perMinute(30)->by(optional($request->user())->id ?: $request->ip());
        });

        $forceHttps = env('FORCE_HTTPS_URLS');
        if ($this->app->environment('production')
            && ($forceHttps === null ? true : filter_var($forceHttps, FILTER_VALIDATE_BOOL))) {
            URL::forceScheme('https');
        }

        ResetPassword::createUrlUsing(function (object $user, string $token): string {
            $frontendUrl = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:5173')), '/');
            $email = urlencode((string) $user->email);

            return "{$frontendUrl}/reset-password?token={$token}&email={$email}";
        });
    }
}
