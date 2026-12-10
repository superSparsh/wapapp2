<?php

use App\Console\Commands\ProcessDataDeletionSchedules;
use App\Domains\Alerts\Console\Commands\SendAccountExpirationReportCommand;
use App\Domains\Alerts\Console\Commands\SendCalendarRemindersCommand;
use App\Domains\Alerts\Console\Commands\SendPlanExpirationAlertsCommand;
use App\Domains\Alerts\Console\Commands\SyncPhoneQualityAndNotifyCommand;
use App\Domains\Audience\Console\Commands\PurgeSoftDeletedContactsCommand;
use App\Domains\Audience\Console\Commands\VerifyListContactsCommand;
use App\Domains\AutomationEvents\Console\Commands\ProcessAutomationEventsCommand;
use App\Domains\Billing\Console\Commands\CheckWalletAutoRechargeCommand;
use App\Domains\Billing\Console\Commands\ProcessSubscriptionRenewalsCommand;
use App\Domains\Billing\Console\Commands\ReconcilePendingWalletRechargesCommand;
use App\Domains\Billing\Console\Commands\ReconcileZohoWalletCommand;
use App\Domains\Billing\Console\Commands\SyncRazorpaySubscriptionsCommand;
use App\Domains\Campaigns\Console\Commands\ProcessDueCampaignsCommand;
use App\Domains\Infrastructure\Oci\Console\Commands\DestroyOciCampaignWorkersCommand;
use App\Domains\Drip\Console\Commands\ProcessDripAutomationsCommand;
use App\Domains\Operations\Console\Commands\ProcessInboundResponsesCommand;
use App\Domains\Operations\Console\Commands\ScheduleIntegrationSyncCommand;
use App\Domains\Operations\Console\Commands\SyncFreeUicQuotaCommand;
use App\Domains\Operations\Console\Commands\SyncMetaPricingCommand;
use App\Domains\Operations\Console\Commands\WhatsAppHealthDigestCommand;
use App\Domains\Operations\Console\Commands\WhatsAppHealthSnapshotCommand;
use App\Domains\Templates\Console\Commands\DeleteSoftDeletedTemplates;
use App\Domains\Templates\Console\Commands\SubmitPendingTemplates;
use App\Domains\Templates\Console\Commands\SyncTemplateStatuses;
use App\Domains\Webhooks\Commands\RetryFailedDeliveriesCommand;
use App\Domains\Webhooks\Console\Commands\MaintainInboundWebhookEventsCommand;
use App\Domains\ThirdParty\Console\Commands\ProcessShopifyWebhooksCommand;
use App\Domains\WhatsappFlow\Console\Commands\CleanOldFlowSubmissions;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(ProcessDataDeletionSchedules::class)->hourly();

// Template lifecycle (legacy: approve + getDetails every minute)
Schedule::command(SubmitPendingTemplates::class)->everyMinute();
Schedule::command(SyncTemplateStatuses::class)->everyMinute();
// Daily: GetChatappTemplateDetail for coded templates - pick up Meta category changes
Schedule::command(SyncTemplateStatuses::class, ['--coded', '--limit=200'])->dailyAt('05:30');
Schedule::command(DeleteSoftDeletedTemplates::class)->everyFifteenMinutes();

// Campaign & automation execution
Schedule::command(ProcessDueCampaignsCommand::class)->everyMinute();
Schedule::command(DestroyOciCampaignWorkersCommand::class)
    ->dailyAt((string) config('oci-workers.ephemeral.nightly_destroy_at', '01:00'))
    ->withoutOverlapping()
    ->onOneServer();
Schedule::command(ProcessDripAutomationsCommand::class)->everyMinute();
Schedule::command(ProcessShopifyWebhooksCommand::class)->everyMinute();
Schedule::command(ProcessAutomationEventsCommand::class)->dailyAt('02:00');
Schedule::command(ProcessInboundResponsesCommand::class)->everyMinute();

// Billing & wallet
Schedule::command(SyncRazorpaySubscriptionsCommand::class)->everyFiveMinutes();
Schedule::command(ProcessSubscriptionRenewalsCommand::class)->everyFiveMinutes();
Schedule::command(CheckWalletAutoRechargeCommand::class)->everyFiveMinutes();
Schedule::command(ReconcilePendingWalletRechargesCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();
Schedule::command(ReconcileZohoWalletCommand::class)->everyThirtyMinutes();

// Integrations sync (Calendly / Google Calendar only - not WhatsApp line profile)
Schedule::command(ScheduleIntegrationSyncCommand::class)->everyFiveMinutes();

// Platform maintenance
Schedule::command(WhatsAppHealthSnapshotCommand::class)->dailyAt('01:00');
Schedule::command(SyncPhoneQualityAndNotifyCommand::class)->dailyAt('00:30');
Schedule::command(WhatsAppHealthDigestCommand::class)->dailyAt('07:30');
Schedule::command(SendPlanExpirationAlertsCommand::class)->dailyAt('00:30');
// Customer engagement: manual / admin only until tested.
// Re-enable later: Schedule::command(\App\Domains\Alerts\Console\Commands\SendCustomerEngagementCommand::class)->dailyAt('10:00');
Schedule::command(SendAccountExpirationReportCommand::class)->monthlyOn(1, '03:30');
Schedule::command(SendCalendarRemindersCommand::class)->everyFiveMinutes();
Schedule::command(SyncMetaPricingCommand::class)->dailyAt('03:00');
Schedule::command(SyncFreeUicQuotaCommand::class)->hourly();
Schedule::command(VerifyListContactsCommand::class)->dailyAt('04:00');
Schedule::command(PurgeSoftDeletedContactsCommand::class)->dailyAt('04:15');
Schedule::command(CleanOldFlowSubmissions::class)->daily();
Schedule::command(RetryFailedDeliveriesCommand::class)->everyFifteenMinutes();

// Inbound webhook hygiene:
// - every 15m: replay stuck status + delete processed/duplicate older than keep_hours (default 12)
// - nightly: full prune of every status past the keep window
if ((bool) config('webhooks.inbound_maintenance.enabled', true)) {
    Schedule::command(MaintainInboundWebhookEventsCommand::class, ['--safe-prune'])
        ->everyFifteenMinutes()
        ->withoutOverlapping(10)
        ->onOneServer();

    Schedule::command(MaintainInboundWebhookEventsCommand::class)
        ->dailyAt((string) config('webhooks.inbound_maintenance.nightly_at', '02:30'))
        ->withoutOverlapping(60)
        ->onOneServer();
}

// Legacy nightly all-customers sync DISABLED - use only per-customer:
//   php artisan legacy:migrate-customer {uid} --force --since=3months
// if ((bool) config('legacy-migration.daily_sync.enabled', true)) {
//     Schedule::command('legacy:sync-daily')
//         ->dailyAt((string) config('legacy-migration.daily_sync.at', '00:00'))
//         ->withoutOverlapping((int) config('legacy-migration.daily_sync.lock_seconds', 82800))
//         ->onOneServer()
//         ->runInBackground();
// }