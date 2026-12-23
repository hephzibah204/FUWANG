<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware) {
        $trustedProxiesRaw = (string) (env('TRUSTED_PROXIES') ?? '');
        $trustedProxies = null; // Trust no proxy unless explicitly configured; '*' made IPs spoofable.
        if (trim($trustedProxiesRaw) !== '') {
            $parts = array_values(array_filter(array_map('trim', explode(',', $trustedProxiesRaw))));
            $trustedProxies = count($parts) === 1 ? $parts[0] : $parts;
        }
        $middleware->trustProxies(at: $trustedProxies);

        $middleware->append(\App\Http\Middleware\BlockPrototypePollution::class);
        $middleware->append(\App\Http\Middleware\ErrorHandlingMiddleware::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->append(\App\Http\Middleware\EnforceHttps::class);
        $middleware->append(\App\Http\Middleware\ContentSecurityPolicy::class);
        $middleware->append(\App\Http\Middleware\ActivityLogMiddleware::class);
        $installerEnabled = filter_var(env('INSTALLER_ENABLED', false), FILTER_VALIDATE_BOOL) && app()->environment(['local', 'testing']);
        if ($installerEnabled) {
            $middleware->append(\App\Http\Middleware\CheckInstallation::class);
        }

        $middleware->appendToGroup('web', \App\Http\Middleware\TrackWebsiteTraffic::class);

        $middleware->validateCsrfTokens(except: [
            'webhooks/*',
            'webhook/*',
            'api/webhooks/*',
            'api/webhook/*',
            'api/vtu/webhook/*',
            'payvessel_webhook.php',
            'palmpay_webhook.php',
            'agent/send-claim-otp',
            'analytics/search-keyword',
        ]);

        $middleware->redirectGuestsTo(function (Request $request) {
            $adminPath = config('app.admin_path', 'admin');
            if ($request->is($adminPath) || $request->is("{$adminPath}/*")) {
                return route('admin.login');
            }
            return route('login');
        });

        $middleware->redirectUsersTo(function (Request $request) {
            $user = $request->user();
            if ($user && $user->enrollmentAgent && session('active_dashboard_mode') !== 'user') {
                return route('agent.dashboard');
            }
            return route('dashboard');
        });
        
        $middleware->alias([
            'google2fa' => \PragmaRX\Google2FALaravel\Middleware::class,
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'super_admin' => \App\Http\Middleware\SuperAdminMiddleware::class,
            'permission' => \App\Http\Middleware\CheckAdminPermission::class,
            'logistics.permission' => \App\Http\Middleware\CheckLogisticsPermission::class,
            'logistics.permission.api' => \App\Http\Middleware\CheckLogisticsPermissionApi::class,
            'logistics.role' => \App\Http\Middleware\RequireLogisticsRole::class,
            'logistics.jwt' => \App\Http\Middleware\LogisticsStaffJwtAuth::class,
            'feature' => \App\Http\Middleware\CheckFeatureToggle::class,
            'admin.security' => \App\Http\Middleware\AdminSecurityMiddleware::class,
            'admin.audit' => \App\Http\Middleware\AdminAuditMiddleware::class,
            'auction_admin.audit' => \App\Http\Middleware\AuctionAdminAuditMiddleware::class,
            'api.token' => \App\Http\Middleware\ApiTokenAuth::class,
            'api.endpoint' => \App\Http\Middleware\DeveloperApiEndpointAccess::class,
            'api.ratelimit' => \App\Http\Middleware\ApiRateLimit::class,
            'api.envelope' => \App\Http\Middleware\ApiErrorEnvelope::class,
            'api.testmode' => \App\Http\Middleware\ApiTestMode::class,
            'api.consent' => \App\Http\Middleware\DeveloperConsentGuard::class,
            'service.ratelimit' => \App\Http\Middleware\ServiceApiRateLimit::class,
            'kyc.enforce' => \App\Http\Middleware\EnforceKycTierLimits::class,
            'ab' => \App\Http\Middleware\AssignAbVariants::class,
            'track.view' => \App\Http\Middleware\LogPageView::class,
            'onboarding' => \App\Http\Middleware\OnboardingMiddleware::class,
            'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
            'parcel.agent' => \App\Http\Middleware\EnsureApprovedParcelAgent::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        \App\Support\Exceptions\ErrorHandler::register($exceptions);
    })->create();
