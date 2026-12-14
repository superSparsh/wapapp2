<?php

use App\Domains\Admin\Http\Middleware\EnsureAdminIsActive;
use App\Domains\Admin\Http\Middleware\EnsureCustomerModuleVisible;
use App\Domains\Admin\Http\Middleware\EnsureCustomerSiteAvailable;
use App\Domains\Admin\Services\ModuleErrorRecorder;
use App\Domains\Alerts\Console\Commands\SendAccountExpirationReportCommand;
use App\Domains\Alerts\Console\Commands\SendCalendarRemindersCommand;
use App\Domains\Alerts\Console\Commands\SendCustomerEngagementCommand;
use App\Domains\Alerts\Console\Commands\SendPlanExpirationAlertsCommand;
use App\Domains\Alerts\Console\Commands\SyncPhoneQualityAndNotifyCommand;
use App\Domains\Api\Http\Middleware\AuthenticateApiToken;
use App\Domains\Audience\Console\Commands\BackfillNonWhatsAppNumbersCommand;
use App\Domains\Audience\Console\Commands\PurgeSoftDeletedContactsCommand;
use App\Domains\Audience\Console\Commands\SyncOptInDeliveryFromMessagesCommand;
use App\Domains\Audience\Console\Commands\VerifyListContactsCommand;
use App\Domains\Auth\Http\Middleware\EnsureEmailIsVerified;
use App\Domains\Auth\Http\Middleware\EnsureTenantAccountAccessible;
use App\Domains\HelpCenter\Http\Middleware\AllowPublicTutorial;
use App\Domains\Auth\Http\Middleware\EnsureTwoFactorVerified;
use App\Domains\Auth\Http\Middleware\InitializeTenancyFromSession;
use App\Domains\Auth\Http\Middleware\RedirectIfAuthenticated;
use App\Domains\MobileApi\Http\Middleware\AuthenticateJwt;
use App\Domains\AutomationEvents\Console\Commands\ProcessAutomationEventsCommand;
use App\Domains\Billing\Console\Commands\CheckWalletAutoRechargeCommand;
use App\Domains\Billing\Console\Commands\ProcessSubscriptionRenewalsCommand;
use App\Domains\Billing\Console\Commands\ReconcilePendingWalletRechargesCommand;
use App\Domains\Billing\Console\Commands\ReconcileZohoWalletCommand;
use App\Domains\Billing\Console\Commands\SyncRazorpaySubscriptionsCommand;
use App\Domains\Campaigns\Console\Commands\ProcessDueCampaignsCommand;
use App\Domains\Campaigns\Console\Commands\SyncCampaignDeliveryFromMessagesCommand;
use App\Domains\Drip\Console\Commands\ProcessDripAutomationsCommand;
use App\Domains\FormBuilder\Console\Commands\CreateScanDemoFormCommand;
use App\Domains\Inbox\Console\Commands\BackfillInboundMediaCommand;
use App\Domains\Inbox\Console\Commands\BackfillInboundReactionsCommand;
use App\Domains\LegacyMigration\Console\ImportLegacyCountryPricingCommand;
use App\Domains\LegacyMigration\Console\ImportLegacyPlansCommand;
use App\Domains\LegacyMigration\Console\ImportLegacySettingsCommand;
use App\Domains\LegacyMigration\Console\LegacyDoctorCommand;
use App\Domains\LegacyMigration\Console\ListLegacyCustomersCommand;
use App\Domains\LegacyMigration\Console\KnowledgeBaseDoctorCommand;
use App\Domains\LegacyMigration\Console\BackfillLegacyAiBotUidsCommand;
use App\Domains\LegacyMigration\Console\MigrateLegacyCustomerCommand;
use App\Domains\LegacyMigration\Console\SyncDailyLegacyCommand;
use App\Domains\Operations\Console\Commands\DiscoverMetaPricingCsvUrlCommand;
use App\Domains\Operations\Console\Commands\ProcessInboundResponsesCommand;
use App\Domains\Operations\Console\Commands\ScheduleIntegrationSyncCommand;
use App\Domains\Operations\Console\Commands\SyncFreeUicQuotaCommand;
use App\Domains\Operations\Console\Commands\SyncMetaPricingCommand;
use App\Domains\Operations\Console\Commands\WhatsAppHealthDigestCommand;
use App\Domains\Operations\Console\Commands\WhatsAppHealthSnapshotCommand;
use App\Domains\Integration\Http\Middleware\EnsureWabaBound;
use App\Domains\Integration\Http\Middleware\RestrictLineContextRoutes;
use App\Domains\Team\Http\Middleware\EnsureAccountOwner;
use App\Domains\Team\Http\Middleware\EnsureManager;
use App\Domains\Team\Http\Middleware\EnsureTeamPermission;
use App\Domains\Team\Http\Middleware\LogTeamMemberMutations;
use App\Domains\Team\Http\Middleware\RedirectTeamMemberDashboard;
use App\Domains\Templates\Console\Commands\DeleteSoftDeletedTemplates;
use App\Domains\Templates\Console\Commands\ExportCarouselPayloadsCommand;
use App\Domains\Templates\Console\Commands\ImportCarouselPayloadsCommand;
use App\Domains\Templates\Console\Commands\ResubmitFailedOptInTemplatesCommand;
use App\Domains\Templates\Console\Commands\SubmitPendingTemplates;
use App\Domains\Templates\Console\Commands\SyncTemplateStatuses;
use App\Domains\ThirdParty\Console\Commands\ProcessShopifyWebhooksCommand;
use App\Domains\Webhooks\Commands\RetryFailedDeliveriesCommand;
use App\Domains\Webhooks\Console\Commands\MaintainInboundWebhookEventsCommand;
use App\Domains\Webhooks\Console\Commands\PruneInboundWebhookEventsCommand;
use App\Domains\Webhooks\Console\Commands\ReplayInboundWebhookEventsCommand;
use App\Domains\WhatsappFlow\Console\Commands\CleanOldFlowSubmissions;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            require base_path('routes/webhooks.php');
            Route::middleware('api')->prefix('api')->group(base_path('routes/mobile.php'));
            Route::middleware('web')->group(base_path('routes/auth.php'));
            Route::middleware('web')->group(base_path('routes/admin.php'));
            Route::middleware(['web', 'tenancy.session', 'auth:web,team', '2fa', 'team.owner', 'waba.bound', 'line.context'])
                ->group(base_path('routes/account.php'));
        },
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', [
        'middleware' => ['web', 'tenancy.session', 'auth:web,team'],
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->redirectGuestsTo(function (Request $request): string {
            if ($request->is('admin') || $request->is('admin/*')) {
                return route('admin.login');
            }

            return route('login');
        });

        $middleware->redirectUsersTo(function (Request $request): string {
            if ($request->is('admin') || $request->is('admin/*') || auth('admin')->check()) {
                return route('admin.dashboard');
            }

            return route('dashboard');
        });

        $middleware->validateCsrfTokens(except: [
            'lists/*/embedded-form-subscribe',
            'lists/*/embedded-form-subscribe-captcha',
            'api/v1/webhooks/shopify/*',
            'webhooks/shopify/*',
            'api/v1/message-uplink/alibaba',
            'api/v1/status-uplink/alibaba',
            'v1/message-uplink/alibaba',
            'v1/status-uplink/alibaba',
        ]);

        // Laravel's middleware priority sorts AuthenticateSession before appended
        // middleware unless we explicitly prepend tenancy initialization first.
        $middleware->prependToPriorityList(
            AuthenticatesSessions::class,
            InitializeTenancyFromSession::class,
        );

        // Show maintenance page before auth redirects guests to /login.
        $middleware->prependToPriorityList(
            \Illuminate\Auth\Middleware\Authenticate::class,
            EnsureCustomerSiteAvailable::class,
        );

        $middleware->api(append: [
            EnsureCustomerSiteAvailable::class,
        ]);

        $middleware->web(
            remove: [
                AuthenticateSession::class,
            ],
            append: [
                InitializeTenancyFromSession::class,
                AuthenticateSession::class,
                EnsureTenantAccountAccessible::class,
                EnsureCustomerSiteAvailable::class,
                EnsureCustomerModuleVisible::class,
                LogTeamMemberMutations::class,
            ],
        );

        $middleware->alias([
            'api.token' => AuthenticateApiToken::class,
            'jwt.auth' => AuthenticateJwt::class,
            'tenant.access' => EnsureTenantAccountAccessible::class,
            'tenancy.session' => InitializeTenancyFromSession::class,
            'tutorials.public' => AllowPublicTutorial::class,
            '2fa' => EnsureTwoFactorVerified::class,
            'verified' => EnsureEmailIsVerified::class,
            'team.owner' => EnsureAccountOwner::class,
            'team.manager' => EnsureManager::class,
            'team.permission' => EnsureTeamPermission::class,
            'team.redirect-dashboard' => RedirectTeamMemberDashboard::class,
            'waba.bound' => EnsureWabaBound::class,
            'line.context' => RestrictLineContextRoutes::class,
            'admin.active' => EnsureAdminIsActive::class,
            'guest' => RedirectIfAuthenticated::class,
            'maintenance.customer' => EnsureCustomerSiteAvailable::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([
            \Illuminate\Broadcasting\BroadcastException::class,
            \Stancl\Tenancy\Contracts\TenantCouldNotBeIdentifiedException::class,
        ]);

        // Path/domain tenant miss should be a clean 404, not a generic 500.
        $exceptions->renderable(function (
            \Stancl\Tenancy\Contracts\TenantCouldNotBeIdentifiedException $e,
            Request $request,
        ) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['message' => 'Not Found.'], 404);
            }

            return response()->view('errors.404', [], 404);
        });

        // Media streams / client aborts often trip Symfony's late header() call after
        // the body already started. Harmless for the client, but floods error logs.
        $exceptions->dontReportWhen(function (Throwable $e): bool {
            if (! $e instanceof ErrorException) {
                return false;
            }

            return str_contains($e->getMessage(), 'Cannot modify header information - headers already sent');
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->ajax()
                || $request->expectsJson(),
        );

        $exceptions->reportable(function (Throwable $e): void {
            if ($e instanceof ErrorException
                && str_contains($e->getMessage(), 'Cannot modify header information - headers already sent')) {
                return;
            }

            try {
                app(ModuleErrorRecorder::class)
                    ->recordException($e);
            } catch (Throwable) {
                //
            }
        });
    })
    ->withCommands([
        ProcessDueCampaignsCommand::class,
        SyncCampaignDeliveryFromMessagesCommand::class,
        \App\Domains\Infrastructure\Oci\Console\Commands\DestroyOciCampaignWorkersCommand::class,
        ProcessDripAutomationsCommand::class,
        CreateScanDemoFormCommand::class,
        ProcessAutomationEventsCommand::class,
        CheckWalletAutoRechargeCommand::class,
        SyncRazorpaySubscriptionsCommand::class,
        ProcessSubscriptionRenewalsCommand::class,
        ReconcilePendingWalletRechargesCommand::class,
        ReconcileZohoWalletCommand::class,
        ProcessInboundResponsesCommand::class,
        BackfillInboundMediaCommand::class,
        BackfillInboundReactionsCommand::class,
        ScheduleIntegrationSyncCommand::class,
        WhatsAppHealthSnapshotCommand::class,
        WhatsAppHealthDigestCommand::class,
        SendCalendarRemindersCommand::class,
        SendPlanExpirationAlertsCommand::class,
        SendCustomerEngagementCommand::class,
        SendAccountExpirationReportCommand::class,
        SyncPhoneQualityAndNotifyCommand::class,
        SyncMetaPricingCommand::class,
        DiscoverMetaPricingCsvUrlCommand::class,
        SyncFreeUicQuotaCommand::class,
        VerifyListContactsCommand::class,
        PurgeSoftDeletedContactsCommand::class,
        BackfillNonWhatsAppNumbersCommand::class,
        SyncOptInDeliveryFromMessagesCommand::class,
        SubmitPendingTemplates::class,
        ResubmitFailedOptInTemplatesCommand::class,
        SyncTemplateStatuses::class,
        DeleteSoftDeletedTemplates::class,
        ExportCarouselPayloadsCommand::class,
        ImportCarouselPayloadsCommand::class,
        RetryFailedDeliveriesCommand::class,
        ReplayInboundWebhookEventsCommand::class,
        PruneInboundWebhookEventsCommand::class,
        MaintainInboundWebhookEventsCommand::class,
        CleanOldFlowSubmissions::class,
        ProcessShopifyWebhooksCommand::class,
        MigrateLegacyCustomerCommand::class,
        BackfillLegacyAiBotUidsCommand::class,
        KnowledgeBaseDoctorCommand::class,
        SyncDailyLegacyCommand::class,
        ListLegacyCustomersCommand::class,
        LegacyDoctorCommand::class,
        ImportLegacyPlansCommand::class,
        ImportLegacySettingsCommand::class,
        ImportLegacyCountryPricingCommand::class,
    ])
    ->create();
