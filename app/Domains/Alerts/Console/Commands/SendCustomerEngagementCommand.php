<?php

declare(strict_types=1);

namespace App\Domains\Alerts\Console\Commands;

use App\Domains\Alerts\Services\CustomerEngagementService;
use App\Models\Tenant;
use App\Support\Console\Concerns\IteratesTenants;
use Illuminate\Console\Command;

class SendCustomerEngagementCommand extends Command
{
    use IteratesTenants;

    protected $signature = 'alerts:customer-engagement
        {--tenants=* : Tenant IDs to process}
        {--dry-run : List who would be emailed without sending}
        {--to= : Comma-separated test recipient emails (implies --force)}
        {--force : Ignore weekly throttle (still requires underuse rules)}';

    protected $description = 'Email connected customers who are underusing WapApp (never-sent / quiet / inactive), weekly until usage resumes.';

    public function handle(CustomerEngagementService $engagement): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $overrideEmails = $this->parseEmails((string) $this->option('to'));
        $force = (bool) $this->option('force') || $overrideEmails !== [];
        $manualTest = $dryRun || $overrideEmails !== [];
        $enabled = (bool) config('operational-alerts.customer_engagement.enabled', false);

        if (! $enabled && ! $manualTest) {
            $this->warn('Customer engagement automation is off (CUSTOMER_ENGAGEMENT_EMAILS_ENABLED=false).');
            $this->line('Test with: --dry-run  or  --to=you@example.com --tenants=TENANT_ID');
            $this->line('Or use Admin → Customer Engagement.');

            return self::SUCCESS;
        }

        if (! $enabled && $manualTest) {
            $this->warn('Automation is off — running manual test only.');
        }

        $sent = 0;
        $skipped = 0;
        $failed = 0;
        /** @var list<array<string, mixed>> $candidates */
        $candidates = [];

        $this->foreachTenant(function (Tenant $tenant) use (
            $engagement,
            $dryRun,
            $overrideEmails,
            $force,
            &$sent,
            &$skipped,
            &$failed,
            &$candidates,
        ): void {
            $result = $engagement->processTenant(
                $tenant,
                dryRun: $dryRun,
                overrideEmails: $overrideEmails !== [] ? $overrideEmails : null,
                force: $force,
            );

            $sent += $result['sent'];
            $skipped += $result['skipped'];
            $failed += $result['failed'];
            foreach ($result['candidates'] as $candidate) {
                $candidates[] = $candidate;
            }
        });

        if ($candidates !== []) {
            $this->table(
                ['Tenant', 'Company', 'Segment', 'Days quiet', 'Emails'],
                collect($candidates)->map(fn (array $row): array => [
                    (string) ($row['tenant_id'] ?? '-'),
                    (string) ($row['company'] ?? '-'),
                    (string) ($row['segment'] ?? '-'),
                    $row['days_since_outbound'] === null ? 'never sent' : (string) $row['days_since_outbound'],
                    implode(', ', (array) ($row['emails'] ?? [])),
                ])->all(),
            );
        }

        if ($dryRun) {
            $this->info(sprintf(
                'Dry-run complete: %d candidate(s), %d skipped.',
                count($candidates),
                $skipped,
            ));
            $this->line('Test send: php artisan alerts:customer-engagement --to=you@example.com --tenants=TENANT_ID');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Customer engagement processed (notified=%d, skipped=%d, failed=%d).',
            $sent,
            $skipped,
            $failed,
        ));

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function parseEmails(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $email): string => strtolower(trim($email)),
            explode(',', $raw),
        ), static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
    }
}
