<?php

declare(strict_types=1);

namespace App\Domains\Alerts\Services;

use App\Enums\MessageDirection;
use App\Enums\UserRole;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class CustomerEngagementService
{
    public function __construct(
        private readonly AlertDispatcher $dispatcher,
    ) {}

    /**
     * @param  list<string>|null  $overrideEmails  When set, send to these instead of the owner (test mode).
     * @return array{sent: int, skipped: int, failed: int, candidates: list<array<string, mixed>>}
     */
    public function processTenant(
        Tenant $tenant,
        bool $dryRun = false,
        ?array $overrideEmails = null,
        bool $force = false,
    ): array {
        $result = [
            'sent' => 0,
            'skipped' => 0,
            'failed' => 0,
            'candidates' => [],
        ];

        $manualTest = $dryRun || ($overrideEmails !== null && $overrideEmails !== []);
        if (! (bool) config('operational-alerts.customer_engagement.enabled', true) && ! $manualTest) {
            $result['skipped']++;

            return $result;
        }

        try {
            $decision = $this->evaluate($tenant, $force);
            if ($decision === null) {
                $result['skipped']++;

                return $result;
            }

            $emails = $overrideEmails !== null && $overrideEmails !== []
                ? $overrideEmails
                : $this->recipientEmails();

            $emails = $this->filterExcludedEmails($emails);
            if ($emails === []) {
                $result['skipped']++;

                return $result;
            }

            $candidate = [
                'tenant_id' => $tenant->id,
                'company' => (string) ($tenant->company_name ?: $tenant->name ?: $tenant->id),
                'segment' => $decision['segment'],
                'days_since_outbound' => $decision['days_since_outbound'],
                'emails' => $emails,
                'customer_name' => $decision['customer_name'],
            ];
            $result['candidates'][] = $candidate;

            if ($dryRun) {
                return $result;
            }

            $sent = $this->dispatcher->customerEngagement(
                emails: $emails,
                customerName: $decision['customer_name'],
                segment: $decision['segment'],
                companyName: $candidate['company'],
            );

            if ($sent) {
                $this->markSent($tenant, $decision['segment']);
                $result['sent']++;
            } else {
                $result['skipped']++;
            }
        } catch (\Throwable $e) {
            $result['failed']++;
            Log::error('Customer engagement failed for tenant', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);
            report($e);
        }

        return $result;
    }

    /**
     * Full usage snapshot for admin UI (does not apply throttle).
     *
     * @return array{
     *   connected: bool,
     *   connected_lines: int,
     *   last_outbound_at: ?string,
     *   days_since_outbound: ?int,
     *   segment: string,
     *   email_due: bool,
     *   customer_name: string,
     *   owner_email: ?string,
     *   last_sent_at: ?string,
     *   last_segment: ?string,
     *   send_count: int,
     *   plan_expired: bool,
     *   recently_notified: bool
     * }
     */
    public function snapshot(Tenant $tenant): array
    {
        $neverSentDays = (int) config('operational-alerts.customer_engagement.never_sent_days', 7);
        $quietDays = (int) config('operational-alerts.customer_engagement.quiet_days', 15);
        $inactiveDays = (int) config('operational-alerts.customer_engagement.inactive_days', 30);
        $followupDays = (int) config('operational-alerts.customer_engagement.followup_days', 7);

        $connectedLines = WhatsappLine::query()
            ->get()
            ->filter(fn (WhatsappLine $line): bool => $line->isConnected())
            ->count();
        $connected = $connectedLines > 0;
        $planExpired = $this->isPlanExpired($tenant);
        $lastOutboundAt = $this->lastOutboundAt();
        $daysSince = $lastOutboundAt !== null
            ? (int) $lastOutboundAt->diffInDays(now())
            : null;

        $owner = User::query()
            ->where('role', UserRole::Owner)
            ->orderBy('id')
            ->first()
            ?? User::query()->orderBy('id')->first();
        $customerName = trim((string) ($owner?->first_name ?: explode(' ', (string) ($owner?->name ?? ''))[0] ?? ''));
        if ($customerName === '') {
            $customerName = 'there';
        }

        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $engagement = is_array($settings['customer_engagement'] ?? null)
            ? $settings['customer_engagement']
            : [];
        $lastSentAt = isset($engagement['last_sent_at']) ? (string) $engagement['last_sent_at'] : null;
        $recentlyNotified = $this->wasRecentlyNotified($tenant, $followupDays);

        $segment = $this->classifySegment(
            connected: $connected,
            planExpired: $planExpired,
            lastOutboundAt: $lastOutboundAt,
            daysSince: $daysSince,
            tenantCreatedAt: $tenant->created_at,
            neverSentDays: $neverSentDays,
            quietDays: $quietDays,
            inactiveDays: $inactiveDays,
        );

        $emailDue = in_array($segment, ['never_sent', 'quiet', 'inactive'], true)
            && ! $recentlyNotified
            && filled($owner?->email);

        return [
            'connected' => $connected,
            'connected_lines' => $connectedLines,
            'last_outbound_at' => $lastOutboundAt?->toIso8601String(),
            'days_since_outbound' => $daysSince,
            'segment' => $segment,
            'email_due' => $emailDue,
            'customer_name' => $customerName,
            'owner_email' => filled($owner?->email) ? (string) $owner->email : null,
            'last_sent_at' => $lastSentAt,
            'last_segment' => isset($engagement['last_segment']) ? (string) $engagement['last_segment'] : null,
            'send_count' => (int) ($engagement['send_count'] ?? 0),
            'plan_expired' => $planExpired,
            'recently_notified' => $recentlyNotified,
        ];
    }

    /**
     * @return array{segment: string, days_since_outbound: ?int, customer_name: string}|null
     */
    public function evaluate(Tenant $tenant, bool $force = false): ?array
    {
        $snap = $this->snapshot($tenant);

        if (! in_array($snap['segment'], ['never_sent', 'quiet', 'inactive'], true)) {
            return null;
        }

        if (! $force && $snap['recently_notified']) {
            return null;
        }

        return [
            'segment' => $snap['segment'],
            'days_since_outbound' => $snap['days_since_outbound'],
            'customer_name' => $snap['customer_name'],
        ];
    }

    /**
     * Admin / forced send of the engagement email.
     *
     * @param  list<string>|null  $overrideEmails
     * @return array{ok: bool, message: string}
     */
    public function sendNow(
        Tenant $tenant,
        bool $force = true,
        ?array $overrideEmails = null,
        ?string $adminName = null,
    ): array {
        $decision = $this->evaluate($tenant, $force);
        if ($decision === null) {
            $snap = $this->snapshot($tenant);

            return [
                'ok' => false,
                'message' => 'Customer is not eligible for engagement email right now (segment: '.$snap['segment'].').',
            ];
        }

        $emails = $overrideEmails !== null && $overrideEmails !== []
            ? $overrideEmails
            : $this->recipientEmails();
        $emails = $this->filterExcludedEmails($emails);

        if ($emails === []) {
            return ['ok' => false, 'message' => 'No eligible recipient email found for this customer.'];
        }

        $company = (string) ($tenant->company_name ?: $tenant->name ?: $tenant->id);
        $this->dispatcher->customerEngagement(
            emails: $emails,
            customerName: $decision['customer_name'],
            segment: $decision['segment'],
            companyName: $company,
        );
        $this->markSent($tenant, $decision['segment']);

        if ($adminName !== null && $adminName !== '') {
            $this->addNote(
                $tenant,
                'Engagement email sent to '.implode(', ', $emails).' (segment: '.$decision['segment'].').',
                'email_sent',
                $adminName,
            );
        }

        return [
            'ok' => true,
            'message' => 'Engagement email sent to '.implode(', ', $emails).'.',
        ];
    }

    public function addNote(Tenant $tenant, string $note, string $actionType, string $adminName): void
    {
        tenancy()->central(function () use ($tenant, $note, $actionType, $adminName): void {
            $fresh = Tenant::query()->find($tenant->id);
            if (! $fresh instanceof Tenant) {
                return;
            }

            $settings = is_array($fresh->settings) ? $fresh->settings : [];
            $engagement = is_array($settings['customer_engagement'] ?? null)
                ? $settings['customer_engagement']
                : [];
            $notes = is_array($engagement['notes'] ?? null) ? $engagement['notes'] : [];
            $notes[] = [
                'note' => trim($note),
                'action_type' => $actionType,
                'admin_name' => $adminName,
                'created_at' => now()->toIso8601String(),
            ];
            $engagement['notes'] = array_slice($notes, -100);
            $settings['customer_engagement'] = $engagement;
            $fresh->forceFill(['settings' => $settings])->save();
        });
    }

    private function classifySegment(
        bool $connected,
        bool $planExpired,
        ?Carbon $lastOutboundAt,
        ?int $daysSince,
        mixed $tenantCreatedAt,
        int $neverSentDays,
        int $quietDays,
        int $inactiveDays,
    ): string {
        if (! $connected) {
            return 'not_connected';
        }

        if ($planExpired) {
            return 'expired';
        }

        if ($lastOutboundAt === null) {
            $createdAt = $tenantCreatedAt instanceof Carbon
                ? $tenantCreatedAt
                : Carbon::parse((string) $tenantCreatedAt);

            if ($createdAt->gt(now()->copy()->subDays($neverSentDays))) {
                return 'waiting';
            }

            return 'never_sent';
        }

        if ($daysSince !== null && $daysSince < $quietDays) {
            return 'active';
        }

        if ($daysSince !== null && $daysSince >= $inactiveDays) {
            return 'inactive';
        }

        return 'quiet';
    }

    private function hasConnectedLine(): bool
    {
        return WhatsappLine::query()
            ->get()
            ->contains(fn (WhatsappLine $line): bool => $line->isConnected());
    }

    private function lastOutboundAt(): ?Carbon
    {
        $createdAt = Message::query()
            ->where('direction', MessageDirection::Outbound)
            ->orderByDesc('created_at')
            ->value('created_at');

        if ($createdAt === null) {
            return null;
        }

        return $createdAt instanceof Carbon
            ? $createdAt
            : Carbon::parse((string) $createdAt);
    }

    private function isPlanExpired(Tenant $tenant): bool
    {
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $raw = $settings['valid_until'] ?? null;
        if ($raw === null || $raw === '') {
            return false;
        }

        try {
            return Carbon::parse((string) $raw)->startOfDay()->lt(now()->startOfDay());
        } catch (\Throwable) {
            return false;
        }
    }

    private function wasRecentlyNotified(Tenant $tenant, int $followupDays): bool
    {
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $engagement = is_array($settings['customer_engagement'] ?? null)
            ? $settings['customer_engagement']
            : [];
        $lastSent = $engagement['last_sent_at'] ?? null;
        if ($lastSent === null || $lastSent === '') {
            return false;
        }

        try {
            return Carbon::parse((string) $lastSent)->gt(now()->subDays($followupDays));
        } catch (\Throwable) {
            return false;
        }
    }

    private function markSent(Tenant $tenant, string $segment): void
    {
        tenancy()->central(function () use ($tenant, $segment): void {
            $fresh = Tenant::query()->find($tenant->id);
            if (! $fresh instanceof Tenant) {
                return;
            }

            $settings = is_array($fresh->settings) ? $fresh->settings : [];
            $engagement = is_array($settings['customer_engagement'] ?? null)
                ? $settings['customer_engagement']
                : [];

            $settings['customer_engagement'] = array_merge($engagement, [
                'last_sent_at' => now()->toIso8601String(),
                'last_segment' => $segment,
                'send_count' => ((int) ($engagement['send_count'] ?? 0)) + 1,
            ]);

            $fresh->forceFill(['settings' => $settings])->save();
        });
    }

    /**
     * Owner email + optional env notify list (CUSTOMER_ENGAGEMENT_NOTIFY_EMAILS).
     *
     * @return list<string>
     */
    private function recipientEmails(): array
    {
        return array_values(array_unique(array_filter(array_merge(
            $this->ownerEmails(),
            (array) config('operational-alerts.customer_engagement.notify_emails', []),
        ))));
    }

    /** @return list<string> */
    private function ownerEmails(): array
    {
        $owner = User::query()
            ->where('role', UserRole::Owner)
            ->orderBy('id')
            ->first();

        if (! filled($owner?->email)) {
            return [];
        }

        return [(string) $owner->email];
    }

    /**
     * @param  list<string>  $emails
     * @return list<string>
     */
    private function filterExcludedEmails(array $emails): array
    {
        $excluded = array_map(
            'strtolower',
            (array) config('operational-alerts.customer_engagement.excluded_emails', []),
        );

        return array_values(array_filter(
            array_unique(array_map(
                static fn (string $email): string => strtolower(trim($email)),
                $emails,
            )),
            static fn (string $email): bool => $email !== ''
                && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                && ! in_array($email, $excluded, true),
        ));
    }
}
