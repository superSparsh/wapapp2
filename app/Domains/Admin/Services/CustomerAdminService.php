<?php

declare(strict_types=1);

namespace App\Domains\Admin\Services;

use App\Domains\Admin\Support\AdminListQuery;
use App\Domains\Tenancy\Services\TenantDatabaseNamingService;
use App\Domains\Tenancy\Services\TenantProvisioner;
use App\Domains\Tenancy\Services\TenantSlugService;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\TenantUserAccountType;
use App\Enums\UserRole;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Template;
use App\Models\Tenant;
use App\Models\TenantUserAccess;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CustomerAdminService
{
    /**
     * @param  array{q?: string, status?: string, sort?: string, direction?: string, date_from?: string, date_to?: string}  $filters
     * @return LengthAwarePaginator<int, Tenant>
     */
    public function paginate(array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = Tenant::query()->with('plan:id,name');

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $query->where(function ($builder) use ($q): void {
                $builder->where('id', 'like', "%{$q}%")
                    ->orWhere('name', 'like', "%{$q}%")
                    ->orWhere('company_name', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%");
            });
        }

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && TenantStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        AdminListQuery::applyDateRange(
            $query,
            'created_at',
            (string) ($filters['date_from'] ?? ''),
            (string) ($filters['date_to'] ?? ''),
        );

        AdminListQuery::applySort(
            $query,
            (string) ($filters['sort'] ?? 'created_at'),
            (string) ($filters['direction'] ?? 'desc'),
            [
                'created_at' => 'created_at',
                'name' => 'name',
                'company_name' => 'company_name',
                'email' => 'email',
                'status' => 'status',
                'id' => 'id',
            ],
            'created_at',
        );

        $paginator = $query->paginate($perPage)->withQueryString();
        $wallets = $this->walletBalancesForTenants($paginator->getCollection());

        $paginator->getCollection()->transform(function (Tenant $tenant) use ($wallets): Tenant {
            $info = $wallets[(string) $tenant->id] ?? ['balance' => null, 'currency' => 'INR'];
            $tenant->setAttribute('wallet_balance', $info['balance']);
            $tenant->setAttribute('wallet_currency', $info['currency']);

            return $tenant;
        });

        return $paginator;
    }

    /**
     * Lightweight per-tenant wallet snapshot for the customers index table.
     *
     * @param  \Illuminate\Support\Collection<int, Tenant>  $tenants
     * @return array<string, array{balance: float|null, currency: string}>
     */
    public function walletBalancesForTenants($tenants): array
    {
        $balances = [];

        $wasInitialized = tenancy()->initialized;
        $previous = $wasInitialized ? tenant() : null;

        if ($wasInitialized) {
            tenancy()->end();
        }

        try {
            foreach ($tenants as $tenant) {
                $tenantId = (string) $tenant->id;
                $balances[$tenantId] = ['balance' => null, 'currency' => 'INR'];

                try {
                    tenancy()->initialize($tenant);
                    $wallet = WalletAccount::query()->first();
                    $balances[$tenantId] = [
                        'balance' => $wallet !== null ? (float) $wallet->balance : null,
                        'currency' => strtoupper((string) ($wallet?->currency ?: 'INR')),
                    ];
                } catch (\Throwable) {
                    // Tenant DB missing / unreachable - leave balance null.
                } finally {
                    if (tenancy()->initialized) {
                        tenancy()->end();
                    }
                }
            }
        } finally {
            if ($wasInitialized && $previous) {
                tenancy()->initialize($previous);
            }
        }

        return $balances;
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(Tenant $tenant): array
    {
        $accessRows = TenantUserAccess::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get();

        $ownerEmail = $accessRows->first()?->email;

        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $validUntil = $this->parseValidUntil($settings);
        $daysLeft = $validUntil === null
            ? null
            : (int) now()->startOfDay()->diffInDays($validUntil->copy()->startOfDay(), false);

        $ops = $this->operationalSnapshot($tenant);

        return [
            'tenant' => $tenant->loadMissing('plan'),
            'access_rows' => $accessRows,
            'owner_email' => $ownerEmail,
            'settings' => $settings,
            'valid_until' => $validUntil,
            'days_left' => $daysLeft,
            'wallet' => $ops['wallet'],
            'subscription' => $ops['subscription'],
            'lines' => $ops['lines'],
            'usage' => $ops['usage'],
            'recent_wallet' => $ops['recent_wallet'],
            // uuid is required — assign-plan / edit forms submit plan by public uuid.
            'plans' => Plan::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get(['id', 'uuid', 'name', 'price', 'currency']),
            'custom_terms' => \Illuminate\Support\Facades\Schema::connection(
                (string) config('tenancy.database.central_connection', config('database.default'))
            )->hasTable('business_custom_terms')
                ? \App\Models\BusinessCustomTerm::query()
                    ->where('tenant_id', $tenant->id)
                    ->first()
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function parseValidUntil(array $settings): ?Carbon
    {
        $raw = $settings['valid_until'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $raw)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Tenant-DB snapshot for the admin customer profile (safe no-op if DB missing).
     *
     * @return array{
     *   wallet: array{balance: float|null, currency: string},
     *   subscription: array{status: string|null, starts_at: string|null, ends_at: string|null, amount: string|null, currency: string|null},
     *   lines: list<array{phone: string, display_name: string, quality: string, tier: string, connected: bool, is_default: bool}>,
     *   usage: array{outbound_7d: int, inbound_7d: int, failed_7d: int, contacts: int, campaigns: int, templates: int, lines_total: int, lines_connected: int},
     *   recent_wallet: list<array{type: string, amount: string, description: string, created_at: string|null}>
     * }
     */
    private function operationalSnapshot(Tenant $tenant): array
    {
        $empty = [
            'wallet' => ['balance' => null, 'currency' => 'INR'],
            'subscription' => [
                'status' => null,
                'starts_at' => null,
                'ends_at' => null,
                'amount' => null,
                'currency' => null,
            ],
            'lines' => [],
            'usage' => [
                'outbound_7d' => 0,
                'inbound_7d' => 0,
                'failed_7d' => 0,
                'contacts' => 0,
                'campaigns' => 0,
                'templates' => 0,
                'lines_total' => 0,
                'lines_connected' => 0,
            ],
            'recent_wallet' => [],
        ];

        $wasInitialized = tenancy()->initialized;
        $previous = $wasInitialized ? tenant() : null;

        if ($wasInitialized) {
            tenancy()->end();
        }

        try {
            tenancy()->initialize($tenant);

            $wallet = WalletAccount::query()->first();
            $subscription = Subscription::query()
                ->where('status', SubscriptionStatus::Active)
                ->latest('id')
                ->first()
                ?? Subscription::query()->latest('id')->first();

            $lines = WhatsappLine::query()
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->get()
                ->map(fn (WhatsappLine $line): array => [
                    'phone' => $line->displayPhone(),
                    'display_name' => (string) ($line->display_name ?? ''),
                    'quality' => strtoupper((string) ($line->quality_rating ?: 'UNKNOWN')),
                    'tier' => (string) ($line->messaging_limit_tier ?: '-'),
                    'connected' => $line->isConnected(),
                    'is_default' => (bool) $line->is_default,
                ])
                ->all();

            $since = now()->subDays(7);

            $outbound = Message::query()
                ->where('direction', MessageDirection::Outbound)
                ->where('created_at', '>=', $since)
                ->count();
            $inbound = Message::query()
                ->where('direction', MessageDirection::Inbound)
                ->where('created_at', '>=', $since)
                ->count();
            $failed = Message::query()
                ->where('status', MessageStatus::Failed)
                ->where('created_at', '>=', $since)
                ->count();

            $recentWallet = WalletTransaction::query()
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(fn (WalletTransaction $tx): array => [
                    'uuid' => (string) $tx->uuid,
                    'type' => $tx->type?->value ?? (string) $tx->type,
                    'amount' => number_format((float) $tx->amount, 2),
                    'description' => (string) ($tx->description ?: '-'),
                    'created_at' => $tx->created_at?->toDateTimeString(),
                ])
                ->all();

            return [
                'wallet' => [
                    'balance' => $wallet !== null ? (float) $wallet->balance : null,
                    'currency' => strtoupper((string) ($wallet?->currency ?: 'INR')),
                ],
                'subscription' => [
                    'status' => $subscription?->status?->value,
                    'starts_at' => $subscription?->starts_at?->toDateTimeString(),
                    'ends_at' => $subscription?->ends_at?->toDateTimeString(),
                    'amount' => $subscription?->amount !== null ? number_format((float) $subscription->amount, 2) : null,
                    'currency' => $subscription?->currency,
                ],
                'lines' => $lines,
                'usage' => [
                    'outbound_7d' => $outbound,
                    'inbound_7d' => $inbound,
                    'failed_7d' => $failed,
                    'contacts' => Contact::query()->count(),
                    'campaigns' => Campaign::query()->count(),
                    'templates' => Template::query()->count(),
                    'lines_total' => count($lines),
                    'lines_connected' => collect($lines)->where('connected', true)->count(),
                ],
                'recent_wallet' => $recentWallet,
            ];
        } catch (\Throwable) {
            return $empty;
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            if ($wasInitialized && $previous) {
                tenancy()->initialize($previous);
            }
        }
    }

    /**
     * @param  array{name?: string, company_name?: string, email?: string, phone?: string, plan_id?: int|null, status?: string, timezone?: string}  $data
     */
    public function update(Tenant $tenant, array $data): Tenant
    {
        $status = Arr::get($data, 'status');
        $nextPlanId = array_key_exists('plan_id', $data)
            ? ($data['plan_id'] !== null && $data['plan_id'] !== '' ? (int) $data['plan_id'] : null)
            : $tenant->plan_id;
        $planChanged = array_key_exists('plan_id', $data) && (int) ($tenant->plan_id ?? 0) !== (int) ($nextPlanId ?? 0);

        $attributes = [
            'name' => Arr::get($data, 'name', $tenant->name),
            'company_name' => Arr::get($data, 'company_name', $tenant->company_name),
            'email' => Arr::get($data, 'email', $tenant->email),
            'phone' => Arr::get($data, 'phone', $tenant->phone),
            'timezone' => Arr::get($data, 'timezone', $tenant->timezone),
        ];

        if (is_string($status) && TenantStatus::tryFrom($status) !== null) {
            $attributes['status'] = $status;
            $attributes['suspended_at'] = $status === TenantStatus::Suspended->value ? ($tenant->suspended_at ?? now()) : null;
        }

        $tenant->fill($attributes)->save();

        // Plan change on edit should refresh validity the same way as Assign Plan.
        if ($planChanged) {
            return $this->assignPlan($tenant, $nextPlanId);
        }

        return $tenant->fresh(['plan']) ?? $tenant;
    }

    public function setStatus(Tenant $tenant, TenantStatus $status): Tenant
    {
        $tenant->status = $status;
        $tenant->suspended_at = $status === TenantStatus::Suspended ? now() : null;
        $tenant->save();

        return $tenant->fresh() ?? $tenant;
    }

    public function assignPlan(Tenant $tenant, ?int $planId): Tenant
    {
        $plan = null;
        if ($planId !== null) {
            $plan = Plan::query()->whereKey($planId)->first();
            if ($plan === null) {
                throw new \InvalidArgumentException('Plan not found.');
            }
        }

        $tenant->plan_id = $planId;

        // Count validity from account create/provision date (not from assign-plan click).
        $startsAt = null;
        $endsAt = null;
        if ($plan !== null) {
            $startsAt = Carbon::parse(
                $tenant->provisioned_at ?? $tenant->created_at ?? now(),
            )->startOfDay();
            $endsAt = $startsAt->copy()->addDays($plan->resolvedValidityDays())->endOfDay();
            $settings = is_array($tenant->settings) ? $tenant->settings : [];
            $settings['valid_until'] = $endsAt->toDateString();
            $tenant->settings = $settings;
        }

        $tenant->save();

        // Keep tenant-DB subscription plan + dates in sync (profile / billing read both).
        $wasInitialized = tenancy()->initialized;
        $previous = $wasInitialized ? tenant() : null;

        try {
            if ($wasInitialized) {
                tenancy()->end();
            }
            tenancy()->initialize($tenant);

            $subscription = Subscription::query()
                ->where('status', SubscriptionStatus::Active)
                ->latest('id')
                ->first();

            if ($plan === null) {
                if ($subscription !== null) {
                    $subscription->forceFill(['plan_id' => null])->save();
                }
            } elseif ($subscription !== null) {
                $subscription->forceFill([
                    'plan_id' => $plan->id,
                    'amount' => $plan->price,
                    'currency' => $plan->currency,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                ])->save();
            } else {
                Subscription::query()->create([
                    'plan_id' => $plan->id,
                    'status' => SubscriptionStatus::Active,
                    'amount' => $plan->price,
                    'currency' => $plan->currency,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                ]);
            }
        } catch (\Throwable) {
            // Tenant DB may be missing during wipe / provisioning — central plan_id / valid_until is enough.
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            if ($wasInitialized && $previous) {
                tenancy()->initialize($previous);
            }
        }

        return $tenant->fresh(['plan']) ?? $tenant;
    }

    public function extendValidity(Tenant $tenant, int $days): Tenant
    {
        if ($days < 1) {
            return $tenant;
        }

        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $current = isset($settings['valid_until'])
            ? Carbon::parse((string) $settings['valid_until'])
            : now();

        if ($current->isPast()) {
            $current = now();
        }

        $settings['valid_until'] = $current->addDays($days)->toDateString();
        $tenant->settings = $settings;
        $tenant->save();

        // Keep tenant DB subscription ends_at in sync so dashboard/profile stay consistent.
        $wasInitialized = tenancy()->initialized;
        $previous = $wasInitialized ? tenant() : null;

        if ($wasInitialized) {
            tenancy()->end();
        }

        try {
            tenancy()->initialize($tenant);
            $subscription = Subscription::query()
                ->where('status', SubscriptionStatus::Active)
                ->latest('id')
                ->first();

            if ($subscription !== null) {
                $subscription->forceFill([
                    'ends_at' => Carbon::parse($settings['valid_until'])->endOfDay(),
                ])->save();
            }
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            if ($wasInitialized && $previous) {
                tenancy()->initialize($previous);
            }
        }

        return $tenant->fresh() ?? $tenant;
    }

    /**
     * Credit tenant wallet from admin (initializes tenancy briefly).
     */
    public function creditWallet(
        Tenant $tenant,
        float $amount,
        string $description = 'Admin wallet top-up',
        ?string $adminName = null,
        ?string $adminEmail = null,
        ?int $adminId = null,
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->withTenantWallet($tenant, function () use ($amount, $description, $adminName, $adminEmail, $adminId): void {
            app(\App\Domains\Billing\Services\WalletService::class)->adminCredit(
                $amount,
                $description,
                [
                    'admin_id' => $adminId,
                    'admin_name' => $adminName,
                    'admin_email' => $adminEmail,
                ],
            );
        });
    }

    /**
     * Debit tenant wallet from admin (initializes tenancy briefly).
     */
    public function debitWallet(
        Tenant $tenant,
        float $amount,
        string $description = 'Admin wallet deduction',
        ?string $adminName = null,
        ?string $adminEmail = null,
        ?int $adminId = null,
    ): void {
        if ($amount <= 0) {
            return;
        }

        $this->withTenantWallet($tenant, function () use ($amount, $description, $adminName, $adminEmail, $adminId): void {
            app(\App\Domains\Billing\Services\WalletService::class)->adminDebit(
                $amount,
                $description,
                [
                    'admin_id' => $adminId,
                    'admin_name' => $adminName,
                    'admin_email' => $adminEmail,
                ],
                allowNegative: false,
            );
        });
    }

    /**
     * Delete a wallet ledger row and reverse its balance impact.
     */
    public function deleteWalletTransaction(Tenant $tenant, string $transactionUuid): void
    {
        $this->withTenantWallet($tenant, function () use ($transactionUuid): void {
            $transaction = WalletTransaction::query()
                ->where('uuid', $transactionUuid)
                ->firstOrFail();

            app(\App\Domains\Billing\Services\WalletService::class)->deleteTransaction($transaction);
        });
    }

    /**
     * @param  callable(): void  $callback
     */
    private function withTenantWallet(Tenant $tenant, callable $callback): void
    {
        $wasInitialized = tenancy()->initialized;
        $previous = $wasInitialized ? tenant() : null;

        if ($wasInitialized) {
            tenancy()->end();
        }

        try {
            tenancy()->initialize($tenant);
            $callback();
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            if ($wasInitialized && $previous) {
                tenancy()->initialize($previous);
            }
        }
    }

    /**
     * Wipe all operational tenant data; keep account + subscription for restore.
     *
     * @return array{tables_wiped: int, central_cleared: int}
     */
    public function wipeAccountData(Tenant $tenant, ?string $adminName = null): array
    {
        return app(TenantAccountWipeService::class)->wipe($tenant, $adminName);
    }

    /**
     * @return array{tenant: Tenant, logs: \Illuminate\Contracts\Pagination\LengthAwarePaginator, scopes: array<string, string>, activeScope: string, filters: array<string, string>, sortOptions: list<array{value: string, label: string, direction: string}>}
     */
    public function activityLogs(
        Tenant $tenant,
        ?string $scope = null,
        int $perPage = 25,
        string $sort = 'created_at',
        string $direction = 'desc',
    ): array {
        $wasInitialized = tenancy()->initialized;
        $previous = $wasInitialized ? tenant() : null;
        $logs = null;

        if ($wasInitialized) {
            tenancy()->end();
        }

        try {
            tenancy()->initialize($tenant);
            $logs = app(\App\Domains\Account\Services\ActivityLogService::class)->paginate(
                $scope !== null && $scope !== '' ? $scope : null,
                $perPage,
                $sort,
                $direction,
            );
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
            if ($previous !== null) {
                tenancy()->initialize($previous);
            }
        }

        if ($logs === null) {
            throw new \RuntimeException('Unable to load activity logs for this customer.');
        }

        return [
            'tenant' => $tenant,
            'logs' => $logs,
            'scopes' => (array) config('billing.activity_log.scopes', []),
            'activeScope' => (string) ($scope ?? ''),
            'filters' => [
                'sort' => $sort,
                'direction' => $direction,
                'scope' => (string) ($scope ?? ''),
            ],
            'sortOptions' => [
                ['value' => 'created_at', 'label' => 'Newest first', 'direction' => 'desc'],
                ['value' => 'created_at', 'label' => 'Oldest first', 'direction' => 'asc'],
                ['value' => 'action', 'label' => 'Action A–Z', 'direction' => 'asc'],
                ['value' => 'scope', 'label' => 'Scope', 'direction' => 'asc'],
            ],
        ];
    }

    public function updateInboxSettings(Tenant $tenant, bool $inboxPhoneMaskingEnabled): Tenant
    {
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $settings['inbox_phone_masking_enabled'] = $inboxPhoneMaskingEnabled;
        $tenant->settings = $settings;
        $tenant->save();

        return $tenant->fresh() ?? $tenant;
    }

    public function setWalletDisplayCurrency(Tenant $tenant, string $currency): Tenant
    {
        $normalized = strtoupper($currency);
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $settings['wallet_display_currency'] = $normalized;
        $tenant->settings = $settings;
        $tenant->save();

        return $tenant->fresh() ?? $tenant;
    }

    /**
     * Provision a new tenant + owner login from the admin panel.
     *
     * @param  array{
     *     company_name: string,
     *     owner_name: string,
     *     email: string,
     *     phone: string,
     *     password: string,
     *     plan_id: int,
     *     timezone?: string|null,
     *     country_code?: string|null,
     *     validity_days?: int|null
     * }  $data
     */
    public function create(array $data): Tenant
    {
        $email = strtolower(trim((string) $data['email']));
        $companyName = trim((string) $data['company_name']);
        $ownerName = trim((string) $data['owner_name']);
        $phoneRaw = trim((string) $data['phone']);
        $phone = PhoneNormalizer::normalize($phoneRaw) ?? preg_replace('/\D+/', '', $phoneRaw) ?: $phoneRaw;
        $password = (string) $data['password'];
        $timezone = trim((string) ($data['timezone'] ?? '')) ?: 'Asia/Kolkata';
        $countryCode = strtoupper(trim((string) ($data['country_code'] ?? '')) ?: 'IN');

        if (TenantUserAccess::findActiveByEmail($email) !== null) {
            throw ValidationException::withMessages([
                'email' => 'This email is already registered to a customer account.',
            ]);
        }

        if (Tenant::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages([
                'email' => 'A customer with this email already exists.',
            ]);
        }

        if (
            $phone !== ''
            && Tenant::query()
                ->whereNotNull('phone')
                ->where('phone', '!=', '')
                ->where(function ($query) use ($phone, $phoneRaw): void {
                    $query->where('phone', $phone)->orWhere('phone', $phoneRaw);
                })
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'phone' => 'A customer with this phone number already exists.',
            ]);
        }

        $plan = Plan::query()->whereKey((int) $data['plan_id'])->where('is_active', true)->first();
        if ($plan === null) {
            throw ValidationException::withMessages([
                'plan' => 'Select an active plan.',
            ]);
        }

        $slugService = app(TenantSlugService::class);
        $namingService = app(TenantDatabaseNamingService::class);
        $tenantSlug = $slugService->generateUnique($companyName !== '' ? $companyName : $email);

        $validityDays = isset($data['validity_days']) && (int) $data['validity_days'] > 0
            ? (int) $data['validity_days']
            : max(1, $plan->resolvedValidityDays());

        $tenant = Tenant::query()->create([
            'id' => $tenantSlug,
            'database_name' => $namingService->forTenantId($tenantSlug),
            'name' => $companyName,
            'company_name' => $companyName,
            'email' => $email,
            'phone' => $phone,
            'status' => TenantStatus::Active,
            'plan_id' => $plan->id,
            'timezone' => $timezone,
            'locale' => 'en',
            'country_code' => $countryCode,
            'provisioned_at' => now(),
            'settings' => [
                'valid_until' => now()->addDays($validityDays)->toDateString(),
                'source' => 'admin_create',
            ],
        ]);

        $tenant->domains()->create([
            'domain' => $tenantSlug,
            'is_primary' => true,
        ]);

        app(TenantProvisioner::class)->ensureDatabase($tenant);

        [$firstName, $lastName] = $this->splitOwnerName($ownerName);

        tenancy()->initialize($tenant);

        try {
            $owner = User::query()->create([
                'name' => $ownerName,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'phone' => $phone,
                'password' => $password,
                'role' => UserRole::Owner,
                'is_active' => true,
            ]);
            $owner->forceFill(['email_verified_at' => now()])->save();
        } finally {
            tenancy()->end();
        }

        TenantUserAccess::query()->create([
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'tenant_id' => $tenant->id,
            'account_type' => TenantUserAccountType::Owner,
            'is_active' => true,
        ]);

        // Sync tenant subscription row with plan + validity.
        $tenant = $this->assignPlan($tenant->fresh() ?? $tenant, (int) $plan->id);

        // Honour admin override for validity when provided.
        if (isset($data['validity_days']) && (int) $data['validity_days'] > 0) {
            $endsAt = now()->addDays((int) $data['validity_days'])->endOfDay();
            $settings = is_array($tenant->settings) ? $tenant->settings : [];
            $settings['valid_until'] = $endsAt->toDateString();
            $tenant->settings = $settings;
            $tenant->save();

            try {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
                tenancy()->initialize($tenant);
                $subscription = Subscription::query()
                    ->where('status', SubscriptionStatus::Active)
                    ->latest('id')
                    ->first();
                $subscription?->forceFill(['ends_at' => $endsAt])->save();
            } catch (\Throwable) {
                // Central valid_until is enough if tenant subscription row is missing.
            } finally {
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
            }
        }

        if (tenancy()->initialized) {
            tenancy()->end();
        }

        return $tenant->fresh(['plan']) ?? $tenant;
    }

    /** @return array{0: string, 1: string} */
    private function splitOwnerName(string $ownerName): array
    {
        $parts = preg_split('/\s+/', trim($ownerName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $firstName = (string) ($parts[0] ?? $ownerName);
        $lastName = count($parts) > 1
            ? (string) $parts[count($parts) - 1]
            : 'User';

        if ($firstName === $lastName) {
            $lastName = 'User';
        }

        return [$firstName, $lastName];
    }
}
