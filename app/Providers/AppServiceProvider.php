<?php

namespace App\Providers;

use App\Services\PushNotificationService;
use Illuminate\Support\ServiceProvider;

use Illuminate\Support\Facades\Blade;
use App\Models\FeatureToggle;
use App\Models\EmailLog;
use App\Models\Transaction;
use App\Models\User;
use App\Observers\TransactionObserver;
use App\Services\Email\EmailNotificationService;
use App\Services\NavigationService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Pagination\Paginator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton('migration.repository', function ($app) {
            $table = $app['config']['database.migrations'] ?? 'migrations';
            $tableName = is_array($table) ? ($table['table'] ?? 'migrations') : $table;

            return new \App\Database\SafeDatabaseMigrationRepository($app['db'], $tableName ?: 'migrations');
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::share('exceptionAsMarkdown', false);

        // P3-02: pagination matches the Bootstrap 5 surface, not Tailwind defaults.
        Paginator::useBootstrapFive();

        // Campaign send limiters (P2-17). The recipient jobs name
        // these; undefined limiters silently disabled throttling.
        RateLimiter::for('email-campaigns', fn () => Limit::perMinute(120));
        RateLimiter::for('sms-campaigns', fn () => Limit::perMinute(60));

        if (str_starts_with((string) config('app.url'), 'https://')
            || app()->environment('production')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
            || (isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] === 'on' || $_SERVER['HTTPS'] === '1'))
        ) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        if (app()->runningInConsole() && !app()->environment('testing')) {
            try {
                \App\Http\Controllers\Admin\SystemDeploymentController::repairMigrationsTable();
            } catch (\Throwable $ignored) {}
        }

        Gate::before(function ($user, $ability) {
            if ($user instanceof \App\Models\Admin && $user->is_super_admin) {
                return true;
            }
        });

        Blade::if('feature', function (string $featureName) {
            return FeatureToggle::isActive($featureName);
        });

        Event::listen(Registered::class, function (Registered $event) {
            if (app()->runningInConsole() && !app()->environment('testing')) {
                return;
            }

            if (!$event->user instanceof User) {
                return;
            }

            try {
                app(EmailNotificationService::class)->sendWelcome($event->user);
                app(PushNotificationService::class)->sendWelcome($event->user);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Welcome notification failed: ' . $e->getMessage());
            }
        });

        Event::listen(Login::class, function (Login $event) {
            if (app()->runningInConsole() && !app()->environment('testing')) {
                return;
            }

            if (!$event->user instanceof User) {
                return;
            }

            $ip = (string) request()->ip();
            $ua = request()->userAgent();
            $at = now()->toIso8601String();

            try {
                app(EmailNotificationService::class)->sendLoginAlert($event->user, $ip, $ua, $at);
                app(PushNotificationService::class)->sendLoginAlert($event->user, $ip, $ua, $at);
            } catch (\Throwable $e) {
                // A login alert failure must never fail the login
                // itself (registration logs the new user in).
                \Illuminate\Support\Facades\Log::warning('Login alert failed: ' . $e->getMessage());
            }
        });

        Event::listen(MessageSent::class, function (MessageSent $event) {
            if (!Schema::hasTable('email_logs')) {
                return;
            }

            $original = $event->sent->getOriginalMessage();
            $headers = $original->getHeaders();
            $logHeader = $headers->get('X-Email-Log-Id');

            if (!$logHeader) {
                return;
            }

            $logId = trim((string) $logHeader->getBody());
            if ($logId === '') {
                return;
            }

            $messageId = $event->sent->getMessageId();

            EmailLog::query()
                ->where('id', $logId)
                ->update([
                    'status' => 'sent',
                    'provider_message_id' => $messageId,
                    'sent_at' => now(),
                ]);
        });

        View::composer('layouts.admin', function ($view) {
            $navigationService = app(NavigationService::class);
            $view->with('adminNavigation', $navigationService->getAdminNavigation());
        });

        View::composer('services.*', function ($view) {
            $data = $view->getData();
            foreach ($data as $key => $value) {
                if ($value instanceof \Illuminate\Database\Eloquent\Collection) {
                    if ($value->isNotEmpty() && $value->first() instanceof \App\Models\CustomApi) {
                        $value->transform(function ($provider) {
                            if (stripos((string) $provider->name, 'vuvaa') !== false || stripos((string) $provider->provider_identifier, 'vuvaa') !== false || stripos((string) $provider->name, 'ninauth') !== false || stripos((string) $provider->provider_identifier, 'ninauth') !== false) {
                                $provider->name = 'Provider 1';
                            } elseif (stripos((string) $provider->name, 'dataverify') !== false || stripos((string) $provider->provider_identifier, 'dataverify') !== false) {
                                $provider->name = 'Provider 2';
                            } else {
                                $hash = crc32((string) $provider->name);
                                $provider->name = 'Provider ' . (($hash % 10) + 3);
                            }
                            return $provider;
                        });
                    }
                }
            }
        });

        try {
            if (Schema::hasTable('api_centers')) {
                $ac = \Illuminate\Support\Facades\DB::table('api_centers')->first();
                if ($ac) {
                    // Register dynamic mailers in memory (Resend & Mailtrap only)
                    $resendKey = $ac->resend_api_key ?: env('MAIL_PASSWORD');
                    $mailtrapPassword = $ac->mailtrap_password ?: env('MAILTRAP_PASSWORD', env('MAILTRAP_API_KEY'));

                    config([
                        'mail.mailers.resend_smtp' => [
                            'transport' => 'smtp',
                            'host' => 'smtp.resend.com',
                            'port' => 587,
                            'encryption' => 'tls',
                            'username' => 'resend',
                            'password' => $resendKey,
                            'timeout' => 15,
                            'local_domain' => env('MAIL_EHLO_DOMAIN', 'fuwa.ng'),
                        ],
                        'mail.mailers.mailtrap_smtp' => [
                            'transport' => 'smtp',
                            'host' => $ac->mailtrap_host ?: env('MAILTRAP_HOST', 'send.smtp.mailtrap.io'),
                            'port' => (int) ($ac->mailtrap_port ?: env('MAILTRAP_PORT', 587)),
                            'encryption' => 'tls',
                            'username' => $ac->mailtrap_username ?: env('MAILTRAP_USERNAME', 'api'),
                            'password' => $mailtrapPassword,
                            'timeout' => 15,
                            'local_domain' => env('MAIL_EHLO_DOMAIN', 'fuwa.ng'),
                        ],
                        'mail.mailers.failover' => [
                            'transport' => 'failover',
                            'mailers' => ['resend_smtp', 'mailtrap_smtp'],
                        ],
                        'mail.mailers.roundrobin' => [
                            'transport' => 'roundrobin',
                            'mailers' => ['resend_smtp', 'mailtrap_smtp'],
                        ],
                    ]);

                    // Determine active mailer from Admin selection (defaults to resend with failover capability)
                    $active = strtolower(trim((string)($ac->active_mailer ?? 'resend')));
                    
                    if ($active === 'mailtrap') {
                        config(['mail.default' => 'mailtrap_smtp']);
                    } elseif ($active === 'failover') {
                        config(['mail.default' => 'failover']);
                    } elseif ($active === 'roundrobin') {
                        config(['mail.default' => 'roundrobin']);
                    } else {
                        // Default to Resend if key exists, otherwise Mailtrap
                        config(['mail.default' => !empty($resendKey) ? 'resend_smtp' : 'mailtrap_smtp']);
                    }
                }
            }
        } catch (\Exception $e) {
            // Safe ignore
        }

        Transaction::observe(TransactionObserver::class);
    }
}
