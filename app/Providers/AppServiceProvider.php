<?php

namespace App\Providers;

use App\Domains\Admin\Services\ModuleErrorRecorder;
use App\Domains\Admin\Support\ErrorModuleResolver;
use App\Domains\Auth\Auth\TenantAwareUserProvider;
use App\Domains\Inbox\Contracts\OutboundMessageGateway;
use App\Domains\Inbox\Services\DelegatingOutboundMessageGateway;
use App\Domains\Support\Contracts\SupportEscalationChannel;
use App\Domains\Support\Services\InboxEscalationChannel;
use App\Domains\Infrastructure\Oci\Contracts\OciContainerInstanceClient;
use App\Domains\Infrastructure\Oci\HttpOciContainerInstanceClient;
use App\Domains\Infrastructure\Oci\LogOciContainerInstanceClient;
use App\Models\Message;
use App\Models\WhatsappLine;
use App\Observers\MessageObserver;
use App\Observers\WhatsappLineObserver;
use App\View\Composers\AdminHeaderComposer;
use App\View\Composers\HeaderComposer;
use App\View\Composers\SidebarComposer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(OutboundMessageGateway::class, DelegatingOutboundMessageGateway::class);

        // Company support bot: Inbox now; swap to Tittu Support channel later.
        $this->app->bind(SupportEscalationChannel::class, InboxEscalationChannel::class);

        $this->app->singleton(\App\Domains\LegacyMigration\Support\MigrationScope::class);

        $this->app->bind(OciContainerInstanceClient::class, function () {
            $driver = (string) config('oci-workers.ephemeral.driver', 'log');

            return match ($driver) {
                'http' => new HttpOciContainerInstanceClient,
                default => new LogOciContainerInstanceClient,
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        if ($this->app->environment('production') || str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // WapApp displays all times in Indian Standard Time (admin + customer).
        config(['app.timezone' => 'Asia/Kolkata']);
        date_default_timezone_set('Asia/Kolkata');
        \Carbon\Carbon::setLocale((string) config('app.locale', 'en'));

        \Illuminate\Support\Facades\Blade::directive('ist', function (string $expression): string {
            return "<?php echo e(format_ist({$expression})); ?>";
        });

        Auth::provider('tenant-eloquent', function ($app, array $config) {
            return new TenantAwareUserProvider($app['hash'], $config['model']);
        });

        View::composer([
            'components.app.header',
            'components.app.user-panel',
            'components.app.header-avatar',
            'components.app.notifications-panel',
            'components.app.impersonation-banner',
            'components.app.admin-area-ribbon',
            'components.app.line-context-banner',
            'components.app.line-context-exit-ribbon',
        ], HeaderComposer::class);

        View::composer([
            'components.admin.header',
            'components.admin.notifications-panel',
        ], AdminHeaderComposer::class);

        View::composer('components.app.sidebar', SidebarComposer::class);

        WhatsappLine::observe(WhatsappLineObserver::class);
        Message::observe(MessageObserver::class);

        Queue::failing(function (JobFailed $event): void {
            try {
                $exception = $event->exception;
                $displayName = $event->job->resolveName();

                // Inbox realtime / Reverb outages should not flood the Errors hub.
                if ($exception instanceof \Illuminate\Broadcasting\BroadcastException
                    || str_contains($displayName, 'BroadcastEvent')
                    || str_contains($displayName, 'Events\\Inbox\\')) {
                    return;
                }

                $resolver = app(ErrorModuleResolver::class);
                $recorder = app(ModuleErrorRecorder::class);
                $module = $resolver->fromDisplayName($displayName);

                $recorder->recordJob(
                    message: $exception->getMessage() !== ''
                        ? $exception->getMessage()
                        : $exception::class,
                    module: $module,
                    source: $displayName,
                    context: [
                        'queue' => $event->job->getQueue(),
                        'connection' => $event->connectionName,
                        'exception' => $exception::class,
                        'trace' => Str::limit($exception->getTraceAsString(), 4000, '…'),
                    ],
                );
            } catch (\Throwable) {
                //
            }
        });
    }

    /**
     * Named limiters used by routes/mobile.php + default api middleware.
     */
    private function configureRateLimiting(): void
    {
        // Default `throttle:api` (api middleware group). Key by bearer token when present
        // so mobile polls aren't shared across all users on the same NAT IP.
        RateLimiter::for('api', function (Request $request) {
            $perMinute = max(30, (int) config('mobile_api.rate_limits.api_per_minute', 120));

            return Limit::perMinute($perMinute)->by($this->rateLimitKey($request, 'api'));
        });

        RateLimiter::for('mobile-auth', function (Request $request) {
            $perMinute = max(5, (int) config('mobile_api.rate_limits.auth_per_minute', 15));

            return Limit::perMinute($perMinute)->by('mobile-auth:'.$request->ip());
        });

        RateLimiter::for('mobile-api', function (Request $request) {
            $perMinute = max(30, (int) config('mobile_api.rate_limits.api_per_minute', 120));

            return Limit::perMinute($perMinute)->by($this->rateLimitKey($request, 'mobile-api'));
        });

        RateLimiter::for('mobile-send', function (Request $request) {
            $perMinute = max(5, (int) config('mobile_api.rate_limits.send_per_minute', 30));

            return Limit::perMinute($perMinute)->by($this->rateLimitKey($request, 'mobile-send'));
        });

        RateLimiter::for('partner-api', function (Request $request) {
            $perMinute = max(10, (int) config('mobile_api.rate_limits.partner_per_minute', 60));

            return Limit::perMinute($perMinute)->by($this->rateLimitKey($request, 'partner-api'));
        });
    }

    private function rateLimitKey(Request $request, string $bucket): string
    {
        $userId = $request->user()?->getAuthIdentifier();
        if ($userId !== null && $userId !== '') {
            return $bucket.':user:'.$userId;
        }

        $token = $request->bearerToken();
        if (is_string($token) && $token !== '') {
            return $bucket.':token:'.hash('xxh3', $token);
        }

        $apiToken = $request->header('X-Api-Token')
            ?? $request->input('api_token')
            ?? $request->input('api-token');
        if (is_string($apiToken) && $apiToken !== '') {
            return $bucket.':api_token:'.hash('xxh3', $apiToken);
        }

        return $bucket.':ip:'.$request->ip();
    }
}
