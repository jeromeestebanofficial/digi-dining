<?php

use App\Http\Controllers\Api\V1\Audit\AuditController as TenantAuditController;
use App\Http\Controllers\Api\V1\Auth\BillingController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\GoogleController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\PinController;
use App\Http\Controllers\Api\V1\Auth\PinRecoveryController;
use App\Http\Controllers\Api\V1\Auth\ProfileController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\RegistrationWhitelistInviteController;
use App\Http\Controllers\Api\V1\Auth\RegistrationWhitelistRequestController;
use App\Http\Controllers\Api\V1\Auth\SecurityController;
use App\Http\Controllers\Api\V1\Auth\StripeWebhookController;
use App\Http\Controllers\Api\V1\Auth\TwoFactorController;
use App\Http\Controllers\Api\V1\Branch\BranchController;
use App\Http\Controllers\Api\V1\Branch\BranchSettingsController;
use App\Http\Controllers\Api\V1\Dashboard\DashboardController;
use App\Http\Controllers\Api\V1\Feedback\FeedbackReportController;
use App\Http\Controllers\Api\V1\Feedback\FeedbackTextController;
use App\Http\Controllers\Api\V1\Finance\ExchangeRateController;
use App\Http\Controllers\Api\V1\Geocoding\ReverseGeocodeController;
use App\Http\Controllers\Api\V1\Inventory\CatalogController;
use App\Http\Controllers\Api\V1\Inventory\InventoryController;
use App\Http\Controllers\Api\V1\Inventory\PayableController;
use App\Http\Controllers\Api\V1\Inventory\PurchaseOrderController;
use App\Http\Controllers\Api\V1\Inventory\RecipeController;
use App\Http\Controllers\Api\V1\Inventory\StocktakeController;
use App\Http\Controllers\Api\V1\Inventory\SupplierController;
use App\Http\Controllers\Api\V1\Inventory\UnitController;
use App\Http\Controllers\Api\V1\Kds\KdsController;
use App\Http\Controllers\Api\V1\Menu\MediaUploadController;
use App\Http\Controllers\Api\V1\Menu\MenuCategoryController;
use App\Http\Controllers\Api\V1\Menu\MenuItemController;
use App\Http\Controllers\Api\V1\Menu\ModifierGroupController;
use App\Http\Controllers\Api\V1\Notification\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\Notification\UserNotificationController;
use App\Http\Controllers\Api\V1\Order\OrderController;
use App\Http\Controllers\Api\V1\Payment\PaymentController;
use App\Http\Controllers\Api\V1\Platform\Audit\AuditController as PlatformAuditController;
use App\Http\Controllers\Api\V1\Platform\Auth\Admin2FAController;
use App\Http\Controllers\Api\V1\Platform\Auth\AdminAccountController;
use App\Http\Controllers\Api\V1\Platform\Auth\AdminLoginController;
use App\Http\Controllers\Api\V1\Platform\Auth\AdminSessionController;
use App\Http\Controllers\Api\V1\Platform\Feedback\FeedbackReportController as PlatformFeedbackReportController;
use App\Http\Controllers\Api\V1\Platform\Impersonation\ImpersonationController as PlatformImpersonationController;
use App\Http\Controllers\Api\V1\Platform\Metrics\MetricsController as PlatformMetricsController;
use App\Http\Controllers\Api\V1\Platform\Plan\PlanController as PlatformPlanController;
use App\Http\Controllers\Api\V1\Platform\RegistrationWhitelist\RegistrationWhitelistController as PlatformRegistrationWhitelistController;
use App\Http\Controllers\Api\V1\Platform\Security\TwoFactorRecoveryCaseController as PlatformTwoFactorRecoveryCaseController;
use App\Http\Controllers\Api\V1\Platform\Settings\AiTextSettingsController as PlatformAiTextSettingsController;
use App\Http\Controllers\Api\V1\Platform\Subscription\SubscriptionOverrideController;
use App\Http\Controllers\Api\V1\Platform\Tenant\TenantController as PlatformTenantController;
use App\Http\Controllers\Api\V1\Platform\User\UserController as PlatformUserController;
use App\Http\Controllers\Api\V1\Public\ContactController;
use App\Http\Controllers\Api\V1\Public\MarketingStatsController;
use App\Http\Controllers\Api\V1\Report\ReportController;
use App\Http\Controllers\Api\V1\Settings\DiscountCodeController;
use App\Http\Controllers\Api\V1\Settings\TaxGroupController;
use App\Http\Controllers\Api\V1\Settings\TaxRateController;
use App\Http\Controllers\Api\V1\Settings\TenantSettingsController;
use App\Http\Controllers\Api\V1\Staff\InvitationAcceptController;
use App\Http\Controllers\Api\V1\Staff\StaffController;
use App\Http\Controllers\Api\V1\Storefront\CustomerOrderController;
use App\Http\Controllers\Api\V1\Storefront\GuestBroadcastAuthController;
use App\Http\Controllers\Api\V1\Storefront\GuestPaymentController;
use App\Http\Controllers\Api\V1\Storefront\StorefrontController;
use App\Http\Controllers\Api\V1\Sync\ClientAuditController;
use App\Http\Controllers\Api\V1\Sync\SyncController;
use App\Http\Controllers\Api\V1\Table\TableController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    // ── Stripe webhook — NO auth, NO CSRF ─────────────────────────────
    Route::post('stripe/webhook', [StripeWebhookController::class, 'handle'])
        ->withoutMiddleware([VerifyCsrfToken::class])
        ->name('stripe.webhook');

    // ── Public Storefront (restaurant micro-site) ─────────────────────
    Route::get('storefront/{subdomain}', [StorefrontController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('storefront.show');

    Route::get('storefront/{subdomain}/qr-context', [CustomerOrderController::class, 'qrContext'])
        ->middleware('throttle:60,1')
        ->name('storefront.qr-context');

    Route::post('storefront/{subdomain}/orders', [CustomerOrderController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('storefront.orders.store');

    Route::get('storefront/{subdomain}/orders/{orderId}', [CustomerOrderController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('storefront.orders.show');

    Route::post('storefront/{subdomain}/orders/{orderId}/feedback', [CustomerOrderController::class, 'submitFeedback'])
        ->middleware('throttle:20,1')
        ->name('storefront.orders.feedback');

    Route::post('storefront/{subdomain}/orders/{orderId}/payment-intent', [GuestPaymentController::class, 'createIntent'])
        ->middleware('throttle:30,1')
        ->name('storefront.orders.payment-intent');

    Route::post('storefront/{subdomain}/orders/{orderId}/payment-confirm', [GuestPaymentController::class, 'confirm'])
        ->middleware('throttle:30,1')
        ->name('storefront.orders.payment-confirm');

    Route::post('storefront/{subdomain}/broadcasting/auth', GuestBroadcastAuthController::class)
        ->middleware('throttle:60,1')
        ->name('storefront.broadcasting.auth');

    /** Landing page aggregates (active tenants, order volume, feedback average). */
    Route::get('public/marketing-stats', MarketingStatsController::class)
        ->middleware('throttle:60,1')
        ->name('public.marketing-stats');

    /** Marketing / company site contact form (reCAPTCHA v2 + email). */
    Route::post('public/contact', ContactController::class)
        ->middleware('throttle:8,1')
        ->name('public.contact');

    Route::get('geocoding/reverse', ReverseGeocodeController::class)
        ->middleware('throttle:30,1')
        ->name('geocoding.reverse');

    // ── Auth (public) ──────────────────────────────────────────────────
    Route::prefix('auth')->name('auth.')->group(function () {

        // Registration
        Route::post('register', [RegisterController::class, 'register'])->middleware('throttle:5,1')->name('register');
        Route::post('login', [LoginController::class, 'login'])->middleware('throttle:10,1')->name('login');
        Route::get('plans', [BillingController::class, 'plans'])->name('plans');
        Route::get('stripe-config', [BillingController::class, 'stripeConfig'])->name('stripe-config');
        Route::post('create-payment-intent', [BillingController::class, 'createPaymentIntent'])->name('create-payment-intent');
        Route::post('verify-payment-intent', [BillingController::class, 'verifyPaymentIntent'])->name('verify-payment-intent');

        // Subdomain availability check
        Route::get('check-subdomain', [RegisterController::class, 'checkSubdomain'])->name('check-subdomain');

        // Registration bootstrap config (billing flag + default plan)
        Route::get('registration-config', [RegisterController::class, 'registrationConfig'])->name('registration-config');

        Route::post('whitelist-request', RegistrationWhitelistRequestController::class)
            ->middleware('throttle:10,1')
            ->name('whitelist-request');
        Route::get('whitelist-invite', RegistrationWhitelistInviteController::class)
            ->middleware('throttle:60,1')
            ->name('whitelist-invite');

        // Google OAuth
        Route::get('google/redirect', [GoogleController::class, 'redirect'])->name('google.redirect');
        Route::get('google/callback', [GoogleController::class, 'callback'])->name('google.callback');

        // Email OTP for registration
        Route::post('send-otp', [OtpController::class, 'send'])
            ->middleware('throttle:5,1')
            ->name('send-otp');
        Route::post('verify-otp', [OtpController::class, 'verify'])
            ->middleware('throttle:10,1')
            ->name('verify-otp');

        // Email verification (link from email)
        Route::get('verify-email/{token}', [EmailVerificationController::class, 'verify'])->name('verify-email');

        // Resend verification email
        Route::post('resend-verification', [EmailVerificationController::class, 'resend'])->name('resend-verification');

        // 2FA login challenge (public — no session token yet)
        Route::post('2fa/challenge', [LoginController::class, 'twoFactorChallenge'])
            ->middleware('throttle:10,1')
            ->name('2fa.challenge');
        Route::post('2fa/recovery/email/request', [LoginController::class, 'requestTwoFactorRecoveryEmail'])
            ->middleware('throttle:5,1')
            ->name('2fa.recovery.email.request');
        Route::post('2fa/recovery/email/complete', [LoginController::class, 'completeTwoFactorRecoveryEmail'])
            ->middleware('throttle:5,1')
            ->name('2fa.recovery.email.complete');

        // Password reset
        Route::post('forgot-password', [PasswordResetController::class, 'sendResetLink'])->middleware('throttle:5,1')->name('forgot-password');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:5,1')->name('reset-password');

        // Staff invitation acceptance (public — invitee has no account yet)
        Route::post('accept-invitation', InvitationAcceptController::class)->middleware('throttle:10,1')->name('accept-invitation');
    });

    // ── Super Admin (platform) ─────────────────────────────────────────
    // Separate guard (admin) + separate table (admins). Never reuses tenant middleware.
    Route::prefix('platform')->name('platform.')->group(function () {
        Route::post('login', [AdminLoginController::class, 'login'])
            ->middleware('throttle:10,1')
            ->name('login');

        Route::middleware('auth:admin')->group(function () {
            Route::get('me', [AdminSessionController::class, 'me'])->name('me');
            Route::post('logout', [AdminSessionController::class, 'logout'])->name('logout');

            // Account security
            Route::prefix('account')->name('account.')->group(function () {
                Route::post('change-password', [AdminAccountController::class, 'changePassword'])->name('change-password');
                Route::post('logout-all-devices', [AdminAccountController::class, 'logoutAllDevices'])->name('logout-all-devices');
            });

            // 2FA (TOTP)
            Route::prefix('2fa')->name('2fa.')->group(function () {
                Route::get('setup', [Admin2FAController::class, 'setup'])->name('setup');
                Route::post('enable', [Admin2FAController::class, 'enable'])->name('enable');
                Route::post('disable', [Admin2FAController::class, 'disable'])->name('disable');
                Route::post('recovery-codes/regenerate', [Admin2FAController::class, 'regenerateCodes'])->name('recovery-codes.regenerate');
            });

            // Platform metrics
            Route::get('metrics', [PlatformMetricsController::class, 'index'])->middleware('admin.permission:platform.metrics.view')->name('metrics');
            Route::get('settings/ai-text', [PlatformAiTextSettingsController::class, 'show'])->name('settings.ai-text.show');
            Route::put('settings/ai-text', [PlatformAiTextSettingsController::class, 'update'])->name('settings.ai-text.update');

            // Audit log explorer
            Route::get('audit', [PlatformAuditController::class, 'index'])->middleware('admin.permission:platform.audit.view')->name('audit');

            Route::get('whitelist', [PlatformRegistrationWhitelistController::class, 'index'])->middleware('admin.permission:platform.whitelist.manage')->name('whitelist.index');
            Route::post('whitelist/{id}/approve', [PlatformRegistrationWhitelistController::class, 'approve'])->middleware('admin.permission:platform.whitelist.manage')->name('whitelist.approve');
            Route::post('whitelist/{id}/reject', [PlatformRegistrationWhitelistController::class, 'reject'])->middleware('admin.permission:platform.whitelist.manage')->name('whitelist.reject');

            // In-app feedback & bug reports (all tenants)
            Route::get('feedback-reports', [PlatformFeedbackReportController::class, 'index'])->middleware('admin.permission:platform.feedback.view')->name('feedback-reports.index');
            Route::get('feedback-reports/{id}', [PlatformFeedbackReportController::class, 'show'])->middleware('admin.permission:platform.feedback.view')->name('feedback-reports.show');
            Route::patch('feedback-reports/{id}/resolve', [PlatformFeedbackReportController::class, 'resolve'])->middleware('admin.permission:platform.feedback.view')->name('feedback-reports.resolve');

            // Tenant management
            Route::prefix('tenants')->name('tenants.')->group(function () {
                Route::get('/', [PlatformTenantController::class, 'index'])->name('index');
                Route::get('{id}', [PlatformTenantController::class, 'show'])->name('show');
                Route::patch('{id}/activate', [PlatformTenantController::class, 'activate'])->name('activate');
                Route::patch('{id}/deactivate', [PlatformTenantController::class, 'deactivate'])->name('deactivate');
                Route::get('{tenantId}/subscription', [SubscriptionOverrideController::class, 'show'])->name('subscription.show');
                Route::patch('{tenantId}/subscription', [SubscriptionOverrideController::class, 'update'])->name('subscription.update');

                // Tenant users (block / unblock)
                Route::get('{tenantId}/users', [PlatformUserController::class, 'index'])->middleware('admin.permission:platform.users.view')->name('users.index');
                Route::patch('{tenantId}/users/{userId}/block', [PlatformUserController::class, 'block'])->middleware('admin.permission:platform.users.manage')->name('users.block');
                Route::patch('{tenantId}/users/{userId}/unblock', [PlatformUserController::class, 'unblock'])->middleware('admin.permission:platform.users.manage')->name('users.unblock');
                Route::post('{tenantId}/users/{userId}/2fa-recovery-cases', [PlatformTwoFactorRecoveryCaseController::class, 'open'])->middleware('admin.permission:platform.users.manage')->name('users.2fa-recovery-cases.open');
            });

            Route::prefix('2fa-recovery-cases')->name('2fa-recovery-cases.')->group(function () {
                Route::post('{id}/start-cooling-off', [PlatformTwoFactorRecoveryCaseController::class, 'startCooldown'])->middleware('admin.permission:platform.users.manage')->name('start-cooling-off');
                Route::post('{id}/finalize', [PlatformTwoFactorRecoveryCaseController::class, 'finalize'])->middleware('admin.permission:platform.users.manage')->name('finalize');
            });

            // Plans (catalog)
            Route::prefix('plans')->name('plans.')->group(function () {
                Route::get('/', [PlatformPlanController::class, 'index'])->name('index');
                Route::post('/', [PlatformPlanController::class, 'store'])->name('store');
                Route::get('{id}', [PlatformPlanController::class, 'show'])->name('show');
                Route::patch('{id}', [PlatformPlanController::class, 'update'])->name('update');
            });

            // Impersonation (audited)
            Route::prefix('impersonations')->name('impersonations.')->group(function () {
                Route::get('/', [PlatformImpersonationController::class, 'index'])->middleware('admin.permission:platform.impersonation.view')->name('index');
                Route::get('active', [PlatformImpersonationController::class, 'active'])->middleware('admin.permission:platform.impersonation.view')->name('active');
                Route::post('/', [PlatformImpersonationController::class, 'start'])->middleware('admin.permission:platform.impersonation.start')->name('start');
                Route::post('{id}/end', [PlatformImpersonationController::class, 'end'])->middleware('admin.permission:platform.impersonation.start')->name('end');
            });
        });
    });

    // ── Protected routes (Sanctum token + security checks required) ────
    // auth.security middleware enforces: is_active, single-session, inactivity timeout.
    // subscription middleware enforces billing state (lockout / readonly).
    // throttle:120,1 — per-IP+user ceiling for multi-device retail environments where
    // several staff terminals share one public IP.
    Route::middleware(['auth:sanctum', 'auth.security', 'subscription', 'branch.access', 'audit.user', 'throttle:api'])->group(function () {

        // Auth
        Route::prefix('auth')->name('auth.')->group(function () {
            Route::post('logout', [LoginController::class, 'logout'])->name('logout');
            Route::get('me', [LoginController::class, 'me'])->name('me');
            Route::get('session', [LoginController::class, 'session'])->name('session');

            Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
            Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');

            // Security dashboard + session management
            Route::get('security', [SecurityController::class, 'show'])->name('security.show');
            Route::post('security/change-password', [SecurityController::class, 'changePassword'])->name('security.change-password');
            Route::patch('security/settings', [SecurityController::class, 'updateSettings'])->name('security.settings');
            Route::get('security/sessions', [SecurityController::class, 'sessions'])->name('security.sessions');
            Route::delete('security/sessions/others', [SecurityController::class, 'revokeOtherSessions'])->name('security.sessions.revoke-others');
            Route::delete('security/sessions/{tokenId}', [SecurityController::class, 'revokeSession'])->name('security.sessions.revoke');

            // PIN management
            Route::prefix('security/pin')->name('security.pin.')->group(function () {
                Route::get('/', [PinController::class, 'status'])->name('status');
                Route::post('change', [PinController::class, 'change'])->name('change');
                Route::post('reset', [PinController::class, 'resetToDefault'])->name('reset');
                // Manager PIN hashes for offline walk-over authorization (`payments.refund` OR `orders.void`).
                Route::get('verify-material/managers', [PinController::class, 'managerVerifyMaterialBundle'])->name('verify-material.managers');
                // Offline PIN verify material — only `owner`/`manager`; see controller for threat model.
                Route::get('verify-material', [PinController::class, 'verifyMaterial'])->name('verify-material');

                Route::prefix('recovery')->name('recovery.')->group(function () {
                    Route::post('email/send', [PinRecoveryController::class, 'sendEmailOtp'])->name('email.send');
                    Route::post('email/verify', [PinRecoveryController::class, 'verifyEmailOtp'])->name('email.verify');
                    Route::post('email/complete', [PinRecoveryController::class, 'completeEmailRecovery'])->name('email.complete');
                    Route::post('manager/request', [PinRecoveryController::class, 'createManagerRequest'])->name('manager.request');
                    Route::get('manager/requests', [PinRecoveryController::class, 'listManagerRequests'])->name('manager.requests.index');
                    Route::get('manager/requests/{id}', [PinRecoveryController::class, 'showManagerRequest'])->name('manager.requests.show');
                    Route::post('manager/requests/{id}/approve', [PinRecoveryController::class, 'approveManagerRequest'])->name('manager.requests.approve');
                    Route::post('manager/requests/{id}/reject', [PinRecoveryController::class, 'rejectManagerRequest'])->name('manager.requests.reject');
                });
            });

            // 2FA management (TOTP)
            Route::prefix('security/2fa')->name('security.2fa.')->group(function () {
                Route::get('setup', [TwoFactorController::class, 'setup'])->name('setup');
                Route::post('enable', [TwoFactorController::class, 'enable'])->name('enable');
                Route::post('disable', [TwoFactorController::class, 'disable'])->name('disable');
                Route::post('recovery-codes/regenerate', [TwoFactorController::class, 'regenerateCodes'])->name('recovery-codes.regenerate');
            });

            // Billing
            Route::get('billing/subscription', [BillingController::class, 'currentSubscription'])->middleware('permission:billing.view')->name('billing.subscription');
            Route::post('billing/change-plan', [BillingController::class, 'changePlan'])->middleware('permission:billing.manage')->name('billing.change-plan');
            Route::post('billing/cancel-at-period-end', [BillingController::class, 'cancelAtPeriodEnd'])->middleware('permission:billing.manage')->name('billing.cancel-at-period-end');
            Route::get('billing/invoices', [BillingController::class, 'invoices'])->middleware('permission:billing.view')->name('billing.invoices');
            Route::get('billing/payment-method', [BillingController::class, 'paymentMethod'])->middleware('permission:billing.view')->name('billing.payment-method');
            Route::post('billing/create-setup-intent', [BillingController::class, 'createSetupIntent'])->middleware('permission:billing.manage')->name('billing.create-setup-intent');
            Route::post('billing/update-payment-method', [BillingController::class, 'updatePaymentMethod'])->middleware('permission:billing.manage')->name('billing.update-payment-method');
        });

        // In-app notifications & preferences (per-user; dashboard permission)
        Route::prefix('notifications')->name('notifications.')->group(function () {
            Route::get('/', [UserNotificationController::class, 'index'])->name('index');
            Route::get('unread-count', [UserNotificationController::class, 'unreadCount'])->name('unread-count');
            Route::post('read-all', [UserNotificationController::class, 'markAllRead'])->name('read-all');
            Route::patch('{id}/read', [UserNotificationController::class, 'markRead'])->name('read');
            Route::patch('{id}/pin', [UserNotificationController::class, 'pin'])->name('pin');
            Route::patch('{id}/unpin', [UserNotificationController::class, 'unpin'])->name('unpin');
            Route::delete('{id}', [UserNotificationController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('notification-preferences')->name('notification-preferences.')->group(function () {
            Route::get('/', [NotificationPreferenceController::class, 'show'])->name('show');
            Route::put('/', [NotificationPreferenceController::class, 'update'])->name('update');
        });

        // Branch Management
        Route::prefix('branches')->name('branches.')->group(function () {
            Route::get('/', [BranchController::class, 'index'])->middleware('permission:branches.view')->name('index');
            Route::post('/', [BranchController::class, 'store'])->middleware(['permission:branches.create', 'plan.feature:max_branches'])->name('store');
            Route::get('/{id}', [BranchController::class, 'show'])->middleware('permission:branches.view')->name('show');
            Route::put('/{id}', [BranchController::class, 'update'])->middleware('permission:branches.update')->name('update');
            Route::delete('/{id}', [BranchController::class, 'destroy'])->middleware('permission:branches.delete')->name('destroy');
            Route::get('/{id}/settings', [BranchSettingsController::class, 'index'])->middleware('permission:branches.view')->name('settings.index');
            Route::put('/{id}/settings', [BranchSettingsController::class, 'update'])->middleware('permission:branches.update')->name('settings.update');
        });

        // Tenant Settings
        Route::prefix('tenant-settings')->name('tenant-settings.')->group(function () {
            Route::get('/', [TenantSettingsController::class, 'index'])->middleware('permission:branches.view')->name('index');
            Route::put('/', [TenantSettingsController::class, 'update'])->middleware('permission:branches.update')->name('update');
            Route::get('base-currency', [TenantSettingsController::class, 'getBaseCurrency'])->middleware('permission:branches.view')->name('base-currency.get');
            Route::patch('base-currency', [TenantSettingsController::class, 'updateBaseCurrency'])->middleware('permission:branches.update')->name('base-currency.update');
        });

        // In-app feedback & bug reports (staff portal)
        Route::prefix('feedback')->name('feedback.')->group(function () {
            Route::post('reports', [FeedbackReportController::class, 'store'])
                ->middleware('permission:feedback.submit')
                ->name('reports.store');
            Route::post('process-description', [FeedbackTextController::class, 'processDescription'])
                ->middleware('permission:feedback.submit')
                ->name('process-description');
        });

        // Menu Management
        Route::prefix('menu')->name('menu.')->group(function () {

            // Categories
            Route::get('categories', [MenuCategoryController::class, 'index'])->middleware('permission:menu.view')->name('categories.index');
            Route::post('categories', [MenuCategoryController::class, 'store'])->middleware('permission:menu.create')->name('categories.store');
            Route::get('categories/{id}', [MenuCategoryController::class, 'show'])->middleware('permission:menu.view')->name('categories.show');
            Route::put('categories/{id}', [MenuCategoryController::class, 'update'])->middleware('permission:menu.update')->name('categories.update');
            Route::delete('categories/{id}', [MenuCategoryController::class, 'destroy'])->middleware('permission:menu.delete')->name('categories.destroy');
            Route::post('categories/reorder', [MenuCategoryController::class, 'reorder'])->middleware('permission:menu.update')->name('categories.reorder');

            // Items
            Route::get('items', [MenuItemController::class, 'index'])->middleware('permission:menu.view')->name('items.index');
            Route::post('items', [MenuItemController::class, 'store'])->middleware('permission:menu.create')->name('items.store');
            Route::post('items/bulk-toggle', [MenuItemController::class, 'bulkToggle'])->middleware('permission:menu.bulk_toggle')->name('items.bulk-toggle');
            Route::get('items/{id}', [MenuItemController::class, 'show'])->middleware('permission:menu.view')->name('items.show');
            Route::put('items/{id}', [MenuItemController::class, 'update'])->middleware('permission:menu.update')->name('items.update');
            Route::delete('items/{id}', [MenuItemController::class, 'destroy'])->middleware('permission:menu.delete')->name('items.destroy');
            Route::patch('items/{id}/toggle', [MenuItemController::class, 'toggle'])->middleware('permission:menu.update')->name('items.toggle');
            Route::post('items/{id}/modifier-groups', [ModifierGroupController::class, 'attachToItem'])->middleware('permission:menu.update')->name('items.modifier-groups.attach');
            Route::delete('items/{id}/modifier-groups/{groupId}', [ModifierGroupController::class, 'detachFromItem'])->middleware('permission:menu.update')->name('items.modifier-groups.detach');

            // Modifier Groups
            Route::get('modifier-groups', [ModifierGroupController::class, 'index'])->middleware('permission:menu.view')->name('modifier-groups.index');
            Route::post('modifier-groups', [ModifierGroupController::class, 'store'])->middleware('permission:menu.create')->name('modifier-groups.store');
            Route::get('modifier-groups/{id}', [ModifierGroupController::class, 'show'])->middleware('permission:menu.view')->name('modifier-groups.show');
            Route::put('modifier-groups/{id}', [ModifierGroupController::class, 'update'])->middleware('permission:menu.update')->name('modifier-groups.update');
            Route::delete('modifier-groups/{id}', [ModifierGroupController::class, 'destroy'])->middleware('permission:menu.delete')->name('modifier-groups.destroy');
            Route::post('modifier-groups/{id}/modifiers', [ModifierGroupController::class, 'addModifier'])->middleware('permission:menu.create')->name('modifier-groups.modifiers.store');
            Route::put('modifier-groups/{groupId}/modifiers/{modifierId}', [ModifierGroupController::class, 'updateModifier'])->middleware('permission:menu.update')->name('modifier-groups.modifiers.update');
            Route::delete('modifier-groups/{groupId}/modifiers/{modifierId}', [ModifierGroupController::class, 'deleteModifier'])->middleware('permission:menu.delete')->name('modifier-groups.modifiers.destroy');

            // Media Upload
            Route::post('upload-image', [MediaUploadController::class, 'upload'])->middleware('permission:menu.create')->name('upload-image');
            Route::delete('delete-image', [MediaUploadController::class, 'delete'])->middleware('permission:menu.delete')->name('delete-image');
        });

        // Orders & KDS
        Route::prefix('orders')->name('orders.')->group(function () {
            Route::get('summary', [OrderController::class, 'summary'])->middleware('permission:orders.view')->name('summary');
            Route::get('/', [OrderController::class, 'index'])->middleware('permission:orders.view')->name('index');
            Route::get('export', [OrderController::class, 'export'])->middleware('permission:orders.view')->name('export');
            Route::get('lookup', [OrderController::class, 'lookup'])->middleware('permission:orders.view')->name('lookup');
            Route::post('/', [OrderController::class, 'store'])->middleware(['permission:orders.create', 'throttle:api-write'])->name('store');
            Route::get('{id}', [OrderController::class, 'show'])->middleware('permission:orders.view')->name('show');
            Route::patch('{id}/status', [OrderController::class, 'updateStatus'])->middleware('permission:orders.create')->name('status');
            Route::post('{id}/cancel', [OrderController::class, 'cancel'])->middleware('permission:orders.cancel')->name('cancel');
            Route::post('{id}/void', [OrderController::class, 'void'])->middleware('permission:orders.void')->name('void');
        });

        Route::prefix('kds')->name('kds.')->group(function () {
            Route::get('queue', [KdsController::class, 'queue'])->middleware('permission:kds.view')->name('queue');
            Route::post('orders/{id}/advance', [KdsController::class, 'advance'])->middleware('permission:kds.advance')->name('orders.advance');
        });

        // Payments
        Route::prefix('payments')->name('payments.')->group(function () {
            Route::get('/', [PaymentController::class, 'index'])->middleware('permission:payments.view')->name('index');
            Route::post('cash', [PaymentController::class, 'recordCash'])->middleware(['permission:orders.create', 'throttle:api-write'])->name('cash');
            Route::post('stripe-intent', [PaymentController::class, 'createIntent'])->middleware(['permission:orders.create', 'throttle:api-write'])->name('stripe-intent');
            Route::get('order/{orderId}', [PaymentController::class, 'forOrder'])->middleware('permission:payments.view')->name('for-order');
            Route::post('{id}/refund', [PaymentController::class, 'refund'])->middleware('permission:payments.refund')->name('refund');
            Route::get('{id}', [PaymentController::class, 'show'])->middleware('permission:payments.view')->name('show');
            Route::post('{id}/confirm', [PaymentController::class, 'confirm'])->middleware('permission:orders.create')->name('confirm');
        });

        // Offline-first sync endpoints (Phase 1).
        // bootstrap = full snapshot for the active branch; pull = incremental delta;
        // push = batched mutations (each op dispatched through the regular controllers
        // with idempotency + version + paid-order + permission middleware applied).
        Route::prefix('sync')->name('sync.')->group(function () {
            Route::get('health', [SyncController::class, 'health'])->name('health');
            Route::get('bootstrap', [SyncController::class, 'bootstrap'])->name('bootstrap');
            Route::get('pull', [SyncController::class, 'pull'])->name('pull');
            Route::post('push', [SyncController::class, 'push'])->name('push');
            // Telemetry sink for client audit batches — never mutates authoritative data.
            Route::post('audit', [ClientAuditController::class, 'ingest'])->name('audit');
        });

        // Inventory Management
        Route::prefix('inventory')->name('inventory.')->group(function () {
            // Static routes MUST be declared before {id} catch-all
            Route::get('/', [InventoryController::class, 'index'])->middleware('permission:inventory.view')->name('index');
            Route::get('stats', [InventoryController::class, 'stats'])->middleware('permission:inventory.view')->name('stats');
            Route::post('/', [InventoryController::class, 'store'])->middleware('permission:inventory.manage')->name('store');
            Route::post('bulk-count', [InventoryController::class, 'bulkCount'])->middleware('permission:inventory.adjust')->name('bulk-count');
            Route::post('reorder', [InventoryController::class, 'reorder'])->middleware('permission:inventory.manage')->name('reorder');
            Route::get('alerts', [InventoryController::class, 'alerts'])->middleware('permission:inventory.view')->name('alerts');
            Route::post('alerts/{id}/resolve', [InventoryController::class, 'resolveAlert'])->middleware('permission:inventory.manage')->name('alerts.resolve');
            Route::get('variance-report', [InventoryController::class, 'varianceReport'])->middleware('permission:inventory.view')->name('variance-report');
            Route::get('expiry-report', [InventoryController::class, 'expiryReport'])->middleware('permission:inventory.view')->name('expiry-report');
            Route::get('expiring-lots', [InventoryController::class, 'expiringLots'])->middleware('permission:inventory.view')->name('expiring-lots');
            Route::get('waste-analytics', [InventoryController::class, 'wasteAnalytics'])->middleware('permission:inventory.view')->name('waste-analytics');
            Route::get('waste-movements', [InventoryController::class, 'wasteMovements'])->middleware('permission:inventory.view')->name('waste-movements');
            Route::post('waste-log', [InventoryController::class, 'wasteLog'])->middleware('permission:inventory.adjust')->name('waste-log');
            Route::get('snapshot', [InventoryController::class, 'snapshot'])->middleware('permission:inventory.view')->name('snapshot');
            Route::get('analytics', [InventoryController::class, 'analytics'])->middleware('permission:inventory.view')->name('analytics');
            Route::get('waste-forecast', [InventoryController::class, 'wasteForecast'])->middleware('permission:inventory.view')->name('waste-forecast');

            // Stocktake sessions (before {id} catch-all)
            Route::get('stocktake-sessions/pending', [StocktakeController::class, 'pending'])->middleware('permission:inventory.view')->name('stocktake.pending');
            Route::get('stocktake-sessions', [StocktakeController::class, 'index'])->middleware('permission:inventory.view')->name('stocktake.index');
            Route::post('stocktake-sessions', [StocktakeController::class, 'store'])->middleware('permission:inventory.adjust')->name('stocktake.store');
            Route::get('stocktake-sessions/{id}', [StocktakeController::class, 'show'])->middleware('permission:inventory.view')->name('stocktake.show');
            Route::patch('stocktake-sessions/{id}', [StocktakeController::class, 'update'])->middleware('permission:inventory.adjust')->name('stocktake.update');
            Route::post('stocktake-sessions/{id}/submit', [StocktakeController::class, 'submit'])->middleware('permission:inventory.adjust')->name('stocktake.submit');
            Route::post('stocktake-sessions/{id}/approve', [StocktakeController::class, 'approve'])->middleware('permission:inventory.manage')->name('stocktake.approve');
            Route::post('stocktake-sessions/{id}/reject', [StocktakeController::class, 'reject'])->middleware('permission:inventory.manage')->name('stocktake.reject');

            // Units sub-resource (before {id} catch-all)
            Route::get('units', [UnitController::class, 'index'])->middleware('permission:inventory.view')->name('units');
            Route::post('units', [UnitController::class, 'store'])->middleware('permission:inventory.manage')->name('units.store');
            Route::get('units/{id}', [UnitController::class, 'show'])->middleware('permission:inventory.view')->name('units.show');
            Route::patch('units/{id}', [UnitController::class, 'update'])->middleware('permission:inventory.manage')->name('units.update');
            Route::delete('units/{id}', [UnitController::class, 'destroy'])->middleware('permission:inventory.manage')->name('units.destroy');

            // {id} catch-all routes MUST be last
            Route::get('{id}', [InventoryController::class, 'show'])->middleware('permission:inventory.view')->name('show');
            Route::patch('{id}', [InventoryController::class, 'update'])->middleware('permission:inventory.manage')->name('update');
            Route::post('{id}/adjust', [InventoryController::class, 'adjust'])->middleware('permission:inventory.adjust')->name('adjust');
            Route::post('{id}/restock', [InventoryController::class, 'restock'])->middleware('permission:inventory.adjust')->name('restock');
            Route::post('{id}/waste', [InventoryController::class, 'waste'])->middleware('permission:inventory.adjust')->name('waste');
            Route::post('{id}/count', [InventoryController::class, 'count'])->middleware('permission:inventory.adjust')->name('count');
            Route::get('{id}/movements', [InventoryController::class, 'movements'])->middleware('permission:inventory.view')->name('movements');
            Route::get('{id}/qr-label', [InventoryController::class, 'qrLabel'])->middleware('permission:inventory.view')->name('qr-label');
            // Lot sub-resource
            Route::get('{id}/lots', [InventoryController::class, 'lots'])->middleware('permission:inventory.view')->name('lots');
            Route::post('{id}/lots', [InventoryController::class, 'storeLot'])->middleware('permission:inventory.adjust')->name('lots.store');
            Route::patch('{id}/lots/{lotId}', [InventoryController::class, 'updateLot'])->middleware('permission:inventory.manage')->name('lots.update');
            Route::get('{id}/lots/{lotId}/qr-label', [InventoryController::class, 'qrLabelLot'])->middleware('permission:inventory.view')->name('lots.qr-label');
            Route::get('{id}/lots/{lotId}/movements', [InventoryController::class, 'lotMovements'])->middleware('permission:inventory.view')->name('lots.movements');
        });

        // Inventory Catalog
        Route::prefix('inventory-catalog')->name('catalog.')->group(function () {
            Route::get('/', [CatalogController::class, 'index'])->middleware('permission:inventory.view')->name('index');
            Route::post('/', [CatalogController::class, 'store'])->middleware('permission:inventory.manage')->name('store');
            Route::get('conversions', [CatalogController::class, 'conversions'])->middleware('permission:inventory.view')->name('conversions');
            Route::post('conversions', [CatalogController::class, 'storeConversion'])->middleware('permission:inventory.manage')->name('conversions.store');
            Route::delete('conversions/{id}', [CatalogController::class, 'destroyConversion'])->middleware('permission:inventory.manage')->name('conversions.destroy');
            Route::post('import-global', [CatalogController::class, 'importGlobal'])->middleware('permission:inventory.manage')->name('import-global');
            Route::get('{id}', [CatalogController::class, 'show'])->middleware('permission:inventory.view')->name('show');
            Route::patch('{id}', [CatalogController::class, 'update'])->middleware('permission:inventory.manage')->name('update');
            Route::delete('{id}', [CatalogController::class, 'destroy'])->middleware('permission:inventory.manage')->name('destroy');
            Route::get('{id}/cost', [CatalogController::class, 'costPerUsageUnit'])->middleware('permission:inventory.view')->name('cost');
        });

        // Recipes
        Route::prefix('recipes')->name('recipes.')->group(function () {
            Route::get('/', [RecipeController::class, 'index'])->middleware('permission:inventory.view')->name('index');
            Route::post('/', [RecipeController::class, 'store'])->middleware('permission:inventory.manage')->name('store');
            Route::post('ingredient-costs', [RecipeController::class, 'ingredientCosts'])->middleware('permission:inventory.view,menu.view')->name('ingredient-costs');
            Route::get('{id}', [RecipeController::class, 'show'])->middleware('permission:inventory.view')->name('show');
            Route::patch('{id}', [RecipeController::class, 'update'])->middleware('permission:inventory.manage')->name('update');
            Route::delete('{id}', [RecipeController::class, 'destroy'])->middleware('permission:inventory.manage')->name('destroy');
            Route::get('{id}/cost', [RecipeController::class, 'cost'])->middleware('permission:inventory.view')->name('cost');
        });

        // Supplier payables (accounts payable / supplier invoices)
        Route::prefix('payables')->name('payables.')->group(function () {
            Route::get('dashboard', [PayableController::class, 'dashboard'])->middleware('permission:inventory.view')->name('dashboard');
            Route::post('/', [PayableController::class, 'store'])->middleware('permission:inventory.manage')->name('store');
            Route::patch('{id}/mark-paid', [PayableController::class, 'markPaid'])->middleware('permission:inventory.manage')->name('mark-paid');
        });

        // Suppliers
        Route::prefix('suppliers')->name('suppliers.')->group(function () {
            Route::get('/', [SupplierController::class, 'index'])->middleware('permission:inventory.view')->name('index');
            Route::post('/', [SupplierController::class, 'store'])->middleware('permission:inventory.manage')->name('store');
            Route::get('{id}', [SupplierController::class, 'show'])->middleware('permission:inventory.view')->name('show');
            Route::patch('{id}', [SupplierController::class, 'update'])->middleware('permission:inventory.manage')->name('update');
            Route::delete('{id}', [SupplierController::class, 'destroy'])->middleware('permission:inventory.manage')->name('destroy');
        });

        // Purchase Orders
        Route::prefix('purchase-orders')->name('po.')->group(function () {
            Route::get('/', [PurchaseOrderController::class, 'index'])->middleware('permission:inventory.view')->name('index');
            Route::post('/', [PurchaseOrderController::class, 'store'])->middleware('permission:inventory.manage')->name('store');
            Route::get('suggested', [PurchaseOrderController::class, 'suggested'])->middleware('permission:inventory.view')->name('suggested');
            Route::get('smart-suggest', [PurchaseOrderController::class, 'smartSuggest'])->middleware('permission:inventory.view')->name('smart-suggest');
            Route::post('from-suggestions', [PurchaseOrderController::class, 'createFromSuggestions'])->middleware('permission:inventory.manage')->name('from-suggestions');
            Route::post('from-smart-suggest', [PurchaseOrderController::class, 'createFromSmartSuggest'])->middleware('permission:inventory.manage')->name('from-smart-suggest');
            Route::post('preview-from-menu', [PurchaseOrderController::class, 'previewFromMenu'])->middleware('permission:inventory.view')->name('preview-from-menu');
            Route::post('from-menu-order', [PurchaseOrderController::class, 'createFromMenuOrder'])->middleware('permission:inventory.manage')->name('from-menu-order');
            Route::post('{id}/notify-supplier', [PurchaseOrderController::class, 'notifySupplier'])->middleware('permission:inventory.manage')->name('notify-supplier');
            Route::patch('{id}', [PurchaseOrderController::class, 'update'])->middleware('permission:inventory.manage')->name('update');
            Route::get('{id}', [PurchaseOrderController::class, 'show'])->middleware('permission:inventory.view')->name('show');
            Route::patch('{id}/status', [PurchaseOrderController::class, 'updateStatus'])->middleware('permission:inventory.manage')->name('status');
            Route::post('{id}/receive', [PurchaseOrderController::class, 'receive'])->middleware('permission:inventory.adjust')->name('receive');
        });

        // Table Management & QR
        Route::prefix('tables')->name('tables.')->group(function () {
            Route::get('/', [TableController::class, 'index'])->middleware('permission:tables.view')->name('index');
            Route::post('/', [TableController::class, 'store'])->middleware('permission:tables.create')->name('store');
            Route::get('{id}', [TableController::class, 'show'])->middleware('permission:tables.view')->name('show');
            Route::patch('{id}', [TableController::class, 'update'])->middleware('permission:tables.update')->name('update');
            Route::delete('{id}', [TableController::class, 'destroy'])->middleware('permission:tables.delete')->name('destroy');
            Route::post('{id}/qr', [TableController::class, 'generateQrCode'])->middleware('permission:tables.qr.manage')->name('qr.generate');
            Route::post('{id}/qr/regenerate', [TableController::class, 'regenerateQrCode'])->middleware('permission:tables.qr.manage')->name('qr.regenerate');
            Route::get('{id}/session', [TableController::class, 'activeSession'])->middleware('permission:tables.view')->name('session');
            Route::post('{id}/session/start', [TableController::class, 'startSession'])->middleware('permission:tables.session.start')->name('session.start');
            Route::post('{id}/session/end', [TableController::class, 'endSessions'])->middleware('permission:tables.session.end')->name('session.end');
            Route::post('{id}/transfer', [TableController::class, 'transfer'])->middleware('permission:tables.transfer')->name('transfer');
            Route::post('{id}/session/timer/start', [TableController::class, 'timerStart'])->middleware('permission:tables.timer')->name('session.timer.start');
            Route::post('{id}/session/timer/stop', [TableController::class, 'timerStop'])->middleware('permission:tables.timer')->name('session.timer.stop');
        });

        // Reports
        Route::prefix('reports')->name('reports.')->group(function () {
            Route::get('sales', [ReportController::class, 'sales'])->middleware('permission:orders.view')->name('sales');
            Route::get('sales/export', [ReportController::class, 'salesExport'])->middleware('permission:reports.export')->name('sales.export');
            Route::get('inventory', [ReportController::class, 'inventory'])->middleware('permission:inventory.view')->name('inventory');
            Route::get('inventory/export', [ReportController::class, 'inventoryExport'])->middleware('permission:reports.export')->name('inventory.export');
            Route::get('business', [DashboardController::class, 'business'])->middleware('permission:dashboard.view')->name('business');
            Route::get('branch-ops', [DashboardController::class, 'branchOps'])->middleware('permission:dashboard.view')->name('branch-ops');
            Route::get('branch-top-items', [DashboardController::class, 'branchTopItems'])->middleware('permission:dashboard.view')->name('branch-top-items');
            Route::get('menu-engineering-matrix', [DashboardController::class, 'menuEngineeringMatrix'])->middleware('permission:dashboard.view')->name('menu-engineering-matrix');
            Route::get('business/export', [DashboardController::class, 'businessExport'])->middleware('permission:reports.export')->name('business.export');
            Route::get('branch-ops/export', [DashboardController::class, 'branchOpsExport'])->middleware('permission:reports.export')->name('branch-ops.export');
        });

        // ── Finance: Exchange Rates ────────────────────────────────────────
        Route::prefix('finance/fx')->name('finance.fx.')->group(function () {
            Route::get('rates', [ExchangeRateController::class, 'latestRates'])->middleware('permission:dashboard.view')->name('rates');
            Route::get('rate', [ExchangeRateController::class, 'getRate'])->middleware('permission:dashboard.view')->name('rate');
            Route::get('eagle-view', [ExchangeRateController::class, 'eagleView'])->middleware('permission:dashboard.view')->name('eagle-view');
        });

        // Discount Codes
        Route::prefix('discount-codes')->name('discounts.')->group(function () {
            Route::get('/', [DiscountCodeController::class, 'index'])->middleware('permission:orders.view')->name('index');
            Route::post('/', [DiscountCodeController::class, 'store'])->middleware('permission:orders.create')->name('store');
            Route::post('validate', [DiscountCodeController::class, 'validate_code'])->middleware('permission:orders.create')->name('validate');
            Route::get('{id}', [DiscountCodeController::class, 'show'])->middleware('permission:orders.view')->name('show');
            Route::patch('{id}', [DiscountCodeController::class, 'update'])->middleware('permission:orders.create')->name('update');
            Route::delete('{id}', [DiscountCodeController::class, 'destroy'])->middleware('permission:orders.create')->name('destroy');
        });

        // Tax Rates
        Route::prefix('tax-rates')->name('tax-rates.')->group(function () {
            Route::get('/', [TaxRateController::class, 'index'])->middleware('permission:orders.view')->name('index');
            Route::get('active', [TaxRateController::class, 'activeBranchRates'])->middleware('permission:orders.view')->name('active');
            Route::post('/', [TaxRateController::class, 'store'])->middleware('permission:orders.create')->name('store');
            Route::patch('{id}', [TaxRateController::class, 'update'])->middleware('permission:orders.create')->name('update');
            Route::delete('{id}', [TaxRateController::class, 'destroy'])->middleware('permission:orders.create')->name('destroy');
        });

        // Tax Groups
        Route::prefix('tax-groups')->name('tax-groups.')->group(function () {
            Route::get('/', [TaxGroupController::class, 'index'])->middleware('permission:orders.view')->name('index');
            Route::post('/', [TaxGroupController::class, 'store'])->middleware('permission:orders.create')->name('store');
            Route::get('{id}', [TaxGroupController::class, 'show'])->middleware('permission:orders.view')->name('show');
            Route::put('{id}', [TaxGroupController::class, 'update'])->middleware('permission:orders.create')->name('update');
            Route::delete('{id}', [TaxGroupController::class, 'destroy'])->middleware('permission:orders.create')->name('destroy');
        });

        // Staff Management
        Route::prefix('staff')->name('staff.')->group(function () {
            Route::get('/', [StaffController::class, 'index'])->middleware('permission:staff.view')->name('index');
            Route::get('roles', [StaffController::class, 'roles'])->middleware('permission:staff.view')->name('roles');
            Route::post('invite', [StaffController::class, 'invite'])->middleware('permission:staff.invite')->name('invite');
            Route::get('invitations', [StaffController::class, 'invitations'])->middleware('permission:staff.view')->name('invitations');
            Route::post('invitations/{id}/resend', [StaffController::class, 'resendInvitation'])->middleware('permission:staff.invite')->name('invitations.resend');
            Route::post('{id}/reset-pin', [StaffController::class, 'resetPin'])->whereNumber('id')->middleware('permission:staff.update')->name('reset-pin');
            Route::patch('{id}/activate', [StaffController::class, 'activate'])->whereNumber('id')->middleware('permission:staff.deactivate')->name('activate');
            Route::patch('{id}/deactivate', [StaffController::class, 'deactivate'])->whereNumber('id')->middleware('permission:staff.deactivate')->name('deactivate');
            Route::patch('{id}/transfer', [StaffController::class, 'transfer'])->whereNumber('id')->middleware('permission:staff.transfer')->name('transfer');
            Route::patch('{id}/role', [StaffController::class, 'updateRole'])->whereNumber('id')->middleware('permission:staff.update')->name('role');
            Route::get('roles/permissions', [StaffController::class, 'getRolePermissions'])->middleware('permission:staff.view')->name('roles.permissions.index');
            Route::put('roles/{roleId}/permissions', [StaffController::class, 'updateRolePermissions'])->middleware('permission:staff.update')->name('roles.permissions.update');
            Route::get('{id}/permissions', [StaffController::class, 'getPermissions'])->whereNumber('id')->middleware('permission:staff.view')->name('permissions.index');
            Route::put('{id}/permissions', [StaffController::class, 'updatePermissions'])->whereNumber('id')->middleware('permission:staff.update')->name('permissions.update');
        });

        // Owner-only tenant audit explorer (staff/manager activity across all branches)
        Route::prefix('audit')->name('audit.')->group(function () {
            Route::get('/', [TenantAuditController::class, 'index'])->name('index');
            Route::get('/export', [TenantAuditController::class, 'export'])->name('export');
        });
    });
});
