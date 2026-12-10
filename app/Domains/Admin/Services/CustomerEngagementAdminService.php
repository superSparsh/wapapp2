<?php

declare(strict_types=1);

namespace App\Domains\Admin\Services;

use App\Domains\Admin\Support\AdminListQuery;
use App\Domains\Alerts\Services\CustomerEngagementService;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerEngagementAdminService
{
    public function __construct(
        private readonly CrossTenantScanner $scanner,
        private readonly CustomerEngagementService $engagement,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{kpi: array<string, int>, items: LengthAwarePaginator<int, array<string, mixed>>, filters: array<string, string>}
     */
    public function report(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $filters = $this->normalizeFilters($filters);
        $rows = $this->buildRows();

        $kpi = [
            'due' => $rows->where('email_due', true)->count(),
            'never_sent' => $rows->where('segment', 'never_sent')->count(),
            'quiet' => $rows->where('segment', 'quiet')->count(),
            'inactive' => $rows->where('segment', 'inactive')->count(),
            'active' => $rows->where('segment', 'active')->count(),
            'waiting' => $rows->where('segment', 'waiting')->count(),
            'not_connected' => $rows->where('segment', 'not_connected')->count(),
            'recently_notified' => $rows->where('recently_notified', true)->count(),
            'total' => $rows->count(),
        ];

        $filtered = AdminListQuery::sortRows(
            $this->applyFilters($rows, $filters),
            $filters['sort'],
            $filters['direction'],
            ['name', 'segment', 'days_quiet', 'last_outbound_at', 'last_sent_at', 'status'],
            'days_quiet',
        );

        $page = max(1, $page);
        $slice = $filtered->forPage($page, $perPage)->values();
        $paginator = new Paginator($slice, $filtered->count(), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'query' => array_filter($filters, static fn ($v) => $v !== null && $v !== ''),
        ]);

        return [
            'kpi' => $kpi,
            'items' => $paginator,
            'filters' => $filters,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(Tenant $tenant): array
    {
        $row = null;
        $this->scanner->map(function (Tenant $t) use (&$row): array {
            $row = $this->rowForTenant($t);

            return [$row];
        }, tenantId: (string) $tenant->id, tenantLimit: null);

        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $engagement = is_array($settings['customer_engagement'] ?? null)
            ? $settings['customer_engagement']
            : [];
        $notes = is_array($engagement['notes'] ?? null) ? $engagement['notes'] : [];

        return [
            'tenant' => $tenant->loadMissing('plan'),
            'row' => $row ?? $this->fallbackRow($tenant),
            'notes' => array_values(array_reverse($notes)),
            'schedule_url' => (string) config(
                'operational-alerts.customer_engagement.schedule_url',
                'https://calendly.com/tekpro-connect/25min',
            ),
        ];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function sendEmail(Tenant $tenant, string $adminName, bool $force = true): array
    {
        $central = Tenant::query()->find($tenant->id);
        if (! $central instanceof Tenant) {
            return ['ok' => false, 'message' => 'Tenant not found.'];
        }

        return $central->run(
            fn (): array => $this->engagement->sendNow($central, force: $force, adminName: $adminName),
        );
    }

    public function addNote(Tenant $tenant, string $note, string $actionType, string $adminName): void
    {
        $this->engagement->addNote($tenant, $note, $actionType, $adminName);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function exportCsv(array $filters = []): StreamedResponse
    {
        $report = $this->report($filters, 1, 100_000);
        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = collect($report['items']->items());

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, [
                'tenant_id',
                'name',
                'email',
                'status',
                'segment',
                'connected',
                'days_quiet',
                'last_outbound_at',
                'email_due',
                'last_sent_at',
                'send_count',
            ]);
            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['id'],
                    $row['name'],
                    $row['email'],
                    $row['status'],
                    $row['segment'],
                    $row['connected'] ? 'yes' : 'no',
                    $row['days_quiet'],
                    $row['last_outbound_at'],
                    $row['email_due'] ? 'yes' : 'no',
                    $row['last_sent_at'],
                    $row['send_count'],
                ]);
            }
            fclose($out);
        }, 'customer-engagement-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function buildRows(): Collection
    {
        return $this->scanner->map(
            fn (Tenant $tenant): array => [$this->rowForTenant($tenant)],
            tenantLimit: null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rowForTenant(Tenant $tenant): array
    {
        // snapshot() reads tenant DB + owner; tenant model settings come from central.
        $central = Tenant::query()->find($tenant->id) ?? $tenant;
        $snap = $this->engagement->snapshot($central);

        $daysQuiet = $snap['days_since_outbound'];
        if ($daysQuiet === null && in_array($snap['segment'], ['never_sent', 'waiting'], true)) {
            $created = $central->created_at instanceof Carbon
                ? $central->created_at
                : Carbon::parse((string) $central->created_at);
            $daysQuiet = (int) $created->diffInDays(now());
        }

        return [
            'id' => (string) $central->id,
            'name' => (string) ($central->company_name ?: $central->name),
            'email' => (string) ($snap['owner_email'] ?: $central->email ?: ''),
            'status' => $central->status?->value ?? '',
            'segment' => $snap['segment'],
            'connected' => $snap['connected'],
            'connected_lines' => $snap['connected_lines'],
            'days_quiet' => $daysQuiet,
            'last_outbound_at' => $snap['last_outbound_at'],
            'email_due' => $snap['email_due'],
            'recently_notified' => $snap['recently_notified'],
            'last_sent_at' => $snap['last_sent_at'],
            'last_segment' => $snap['last_segment'],
            'send_count' => $snap['send_count'],
            'plan_expired' => $snap['plan_expired'],
            'customer_name' => $snap['customer_name'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fallbackRow(Tenant $tenant): array
    {
        return [
            'id' => (string) $tenant->id,
            'name' => (string) ($tenant->company_name ?: $tenant->name),
            'email' => (string) ($tenant->email ?? ''),
            'status' => $tenant->status?->value ?? '',
            'segment' => 'not_connected',
            'connected' => false,
            'connected_lines' => 0,
            'days_quiet' => null,
            'last_outbound_at' => null,
            'email_due' => false,
            'recently_notified' => false,
            'last_sent_at' => null,
            'last_segment' => null,
            'send_count' => 0,
            'plan_expired' => false,
            'customer_name' => 'there',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, string>
     */
    private function normalizeFilters(array $filters): array
    {
        $sort = (string) ($filters['sort'] ?? 'days_quiet');
        $direction = strtolower((string) ($filters['direction'] ?? 'desc'));
        if (! in_array($sort, ['name', 'segment', 'days_quiet', 'last_outbound_at', 'last_sent_at', 'status'], true)) {
            $sort = 'days_quiet';
        }
        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'desc';
        }

        return [
            'q' => trim((string) ($filters['q'] ?? '')),
            'segment' => (string) ($filters['segment'] ?? 'due'),
            'connected' => (string) ($filters['connected'] ?? ''),
            'notified' => (string) ($filters['notified'] ?? ''),
            'status' => (string) ($filters['status'] ?? ''),
            'days_min' => trim((string) ($filters['days_min'] ?? '')),
            'days_max' => trim((string) ($filters['days_max'] ?? '')),
            'sort' => $sort,
            'direction' => $direction,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function applyFilters(Collection $rows, array $filters): Collection
    {
        if ($filters['q'] !== '') {
            $q = strtolower($filters['q']);
            $rows = $rows->filter(function (array $row) use ($q): bool {
                return str_contains(strtolower($row['id']), $q)
                    || str_contains(strtolower($row['name']), $q)
                    || str_contains(strtolower($row['email']), $q);
            });
        }

        $segment = $filters['segment'];
        $rows = match ($segment) {
            'due' => $rows->where('email_due', true),
            'never_sent', 'quiet', 'inactive', 'active', 'waiting', 'not_connected', 'expired' => $rows->where('segment', $segment),
            'underusing' => $rows->whereIn('segment', ['never_sent', 'quiet', 'inactive']),
            'all', '' => $rows,
            default => $rows,
        };

        if ($filters['connected'] === 'yes') {
            $rows = $rows->where('connected', true);
        } elseif ($filters['connected'] === 'no') {
            $rows = $rows->where('connected', false);
        }

        if ($filters['notified'] === 'never') {
            $rows = $rows->filter(fn (array $r): bool => blank($r['last_sent_at'] ?? null));
        } elseif ($filters['notified'] === 'recent') {
            $rows = $rows->where('recently_notified', true);
        } elseif ($filters['notified'] === 'due') {
            $rows = $rows->where('email_due', true);
        }

        if ($filters['status'] !== '' && TenantStatus::tryFrom($filters['status']) !== null) {
            $rows = $rows->where('status', $filters['status']);
        }

        if ($filters['days_min'] !== '' && is_numeric($filters['days_min'])) {
            $min = (int) $filters['days_min'];
            $rows = $rows->filter(fn (array $r): bool => $r['days_quiet'] !== null && (int) $r['days_quiet'] >= $min);
        }

        if ($filters['days_max'] !== '' && is_numeric($filters['days_max'])) {
            $max = (int) $filters['days_max'];
            $rows = $rows->filter(fn (array $r): bool => $r['days_quiet'] !== null && (int) $r['days_quiet'] <= $max);
        }

        return $rows->values();
    }
}
