<?php

declare(strict_types=1);

namespace App\Domains\Admin\Services;

use App\Enums\TenantStatus;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class CustomerModuleAccessService
{
    public const SETTING_KEY = 'customer_modules.state';

    public const CACHE_KEY = 'platform.customer_modules.state';

    public const CACHE_TTL_SECONDS = 30;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function catalog(): array
    {
        return (array) config('customer-modules.modules', []);
    }

    /**
     * @return array<string, string>
     */
    public function groups(): array
    {
        return (array) config('customer-modules.groups', []);
    }

    public function hasModule(string $key): bool
    {
        return array_key_exists($key, $this->catalog());
    }

    /**
     * @return array<string, array{enabled: bool, hidden_tenant_ids: list<string>, note: string, updated_at: ?string, updated_by: ?string}>
     */
    public function state(): array
    {
        $stored = $this->stored();
        $state = [];

        foreach ($this->catalog() as $key => $module) {
            $row = is_array($stored[$key] ?? null) ? $stored[$key] : [];
            $hidden = [];

            foreach ((array) ($row['hidden_tenant_ids'] ?? []) as $tenantId) {
                $tenantId = trim((string) $tenantId);
                if ($tenantId !== '') {
                    $hidden[] = $tenantId;
                }
            }

            $state[$key] = [
                'enabled' => array_key_exists('enabled', $row) ? (bool) $row['enabled'] : true,
                'hidden_tenant_ids' => array_values(array_unique($hidden)),
                'note' => trim((string) ($row['note'] ?? '')),
                'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
                'updated_by' => isset($row['updated_by']) ? (string) $row['updated_by'] : null,
            ];
        }

        return $state;
    }

    /**
     * @return array{enabled: bool, hidden_tenant_ids: list<string>, note: string, updated_at: ?string, updated_by: ?string}
     */
    public function moduleState(string $key): array
    {
        return $this->state()[$key] ?? [
            'enabled' => true,
            'hidden_tenant_ids' => [],
            'note' => '',
            'updated_at' => null,
            'updated_by' => null,
        ];
    }

    public function visibleForTenant(string $module, ?string $tenantId): bool
    {
        if (! $this->hasModule($module)) {
            return true;
        }

        $row = $this->moduleState($module);

        if (! $row['enabled']) {
            return false;
        }

        if ($tenantId === null || $tenantId === '') {
            return true;
        }

        return ! in_array($tenantId, $row['hidden_tenant_ids'], true);
    }

    public function visibleRoute(?string $routeName, ?string $tenantId, ?string $aiType = null): bool
    {
        $module = $this->moduleForRoute($routeName, $aiType);

        if ($module === null) {
            return true;
        }

        return $this->visibleForTenant($module, $tenantId);
    }

    public function moduleForRoute(?string $routeName, ?string $aiType = null): ?string
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        if ($routeName === 'automation.ai-create') {
            return match ($aiType) {
                'drip' => 'drip',
                'flow' => 'whatsapp_flows',
                default => 'chatbot',
            };
        }

        foreach ($this->catalog() as $key => $module) {
            foreach ((array) ($module['except_routes'] ?? []) as $pattern) {
                if ($this->matches((string) $pattern, $routeName)) {
                    continue 2;
                }
            }

            foreach ((array) ($module['routes'] ?? []) as $pattern) {
                if ($this->matches((string) $pattern, $routeName)) {
                    return $key;
                }
            }
        }

        return null;
    }

    public function moduleForNavRoute(?string $routeName): ?string
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        foreach ($this->catalog() as $key => $module) {
            if (in_array($routeName, (array) ($module['nav_routes'] ?? []), true)) {
                return $key;
            }
        }

        return $this->moduleForRoute($routeName);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function filterNavItems(array $items, ?string $tenantId): array
    {
        $filtered = [];

        foreach ($items as $item) {
            if (! empty($item['children']) && is_array($item['children'])) {
                $children = [];

                foreach ($item['children'] as $child) {
                    $module = $this->moduleForNavRoute((string) ($child['route'] ?? ''));
                    if ($module !== null && ! $this->visibleForTenant($module, $tenantId)) {
                        continue;
                    }
                    $children[] = $child;
                }

                if ($children === []) {
                    continue;
                }

                $item['children'] = array_values($children);
                $parentModule = $this->moduleForNavRoute((string) ($item['route'] ?? ''));
                if ($parentModule !== null && ! $this->visibleForTenant($parentModule, $tenantId)) {
                    $item['route'] = (string) ($children[0]['route'] ?? $item['route']);
                }

                $filtered[] = $item;

                continue;
            }

            $module = $this->moduleForNavRoute((string) ($item['route'] ?? ''));
            if ($module !== null && ! $this->visibleForTenant($module, $tenantId)) {
                continue;
            }

            $filtered[] = $item;
        }

        return array_values($filtered);
    }

    /**
     * @param  list<string>  $hiddenTenantIds
     */
    public function saveModule(string $key, bool $enabled, array $hiddenTenantIds, string $note, ?string $updatedBy): void
    {
        if (! $this->hasModule($key)) {
            return;
        }

        $allowed = Tenant::query()
            ->whereIn('id', $hiddenTenantIds)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $state = $this->stored();
        $state[$key] = [
            'enabled' => $enabled,
            'hidden_tenant_ids' => array_values(array_unique($allowed)),
            'note' => Str::limit(trim($note), 500, ''),
            'updated_at' => now()->toDateTimeString(),
            'updated_by' => $updatedBy,
        ];

        $this->persist($state);
    }

    public function resetModule(string $key): void
    {
        if (! $this->hasModule($key)) {
            return;
        }

        $state = $this->stored();
        unset($state[$key]);
        $this->persist($state);
    }

    /**
     * @return array{total: int, visible_to_all: int, globally_off: int, limited: int}
     */
    public function summary(): array
    {
        $state = $this->state();
        $globallyOff = 0;
        $limited = 0;
        $visibleToAll = 0;

        foreach ($state as $row) {
            if (! $row['enabled']) {
                $globallyOff++;
            } elseif ($row['hidden_tenant_ids'] !== []) {
                $limited++;
            } else {
                $visibleToAll++;
            }
        }

        return [
            'total' => count($state),
            'visible_to_all' => $visibleToAll,
            'globally_off' => $globallyOff,
            'limited' => $limited,
        ];
    }

    /**
     * @return list<array{id: string, label: string, email: string, status: string}>
     */
    public function selectableCustomers(array $alsoInclude = []): array
    {
        $query = Tenant::query()
            ->where(function ($builder) use ($alsoInclude): void {
                $builder->where('status', TenantStatus::Active);
                if ($alsoInclude !== []) {
                    $builder->orWhereIn('id', $alsoInclude);
                }
            })
            ->orderBy('company_name')
            ->orderBy('name');

        return $query->get(['id', 'name', 'company_name', 'email', 'status'])
            ->map(function (Tenant $tenant): array {
                $company = trim((string) ($tenant->company_name ?: $tenant->name));

                return [
                    'id' => (string) $tenant->id,
                    'label' => $company !== '' ? $company : (string) $tenant->id,
                    'email' => (string) $tenant->email,
                    'status' => $tenant->status instanceof TenantStatus ? $tenant->status->value : (string) $tenant->status,
                ];
            })
            ->all();
    }

    public function currentTenantId(): ?string
    {
        try {
            if (function_exists('tenancy') && tenancy()->initialized) {
                $id = tenant('id');

                return $id !== null ? (string) $id : null;
            }
        } catch (Throwable) {
            //
        }

        $sessionId = session('auth.tenant_id');

        return is_string($sessionId) && $sessionId !== '' ? $sessionId : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        try {
            if (! Schema::connection((new PlatformSetting)->getConnectionName())->hasTable('platform_settings')) {
                return [];
            }

            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
                $raw = PlatformSetting::query()->where('key', self::SETTING_KEY)->value('value');
                $decoded = is_string($raw) ? json_decode($raw, true) : null;

                return is_array($decoded) ? $decoded : [];
            });
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function persist(array $state): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => self::SETTING_KEY],
            ['value' => json_encode($state)],
        );

        Cache::forget(self::CACHE_KEY);
    }

    private function matches(string $pattern, string $routeName): bool
    {
        $pattern = trim($pattern);

        if ($pattern === '') {
            return false;
        }

        if (! str_contains($pattern, '*')) {
            return $routeName === $pattern;
        }

        $regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/';

        return (bool) preg_match($regex, $routeName);
    }
}
