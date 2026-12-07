<?php

declare(strict_types=1);

namespace App\Domains\Auth\Services;

use App\Domains\Auth\Exceptions\AccountInactiveException;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Blocks suspended / expired customer tenants from logging in or staying signed in.
 */
final class TenantAccessGuard
{
    public function assertAccessible(?Tenant $tenant = null): void
    {
        $tenant ??= tenant();

        if (! $tenant instanceof Tenant) {
            return;
        }

        // Always re-read central row so admin suspend/extend is immediate.
        $fresh = tenancy()->central(fn () => Tenant::query()->find($tenant->getTenantKey()));
        if (! $fresh instanceof Tenant) {
            throw AccountInactiveException::make();
        }

        if ($fresh->status === TenantStatus::Suspended) {
            throw AccountInactiveException::suspended();
        }

        if ($this->isExpired($fresh)) {
            throw AccountInactiveException::expired();
        }
    }

    public function isExpired(Tenant $tenant): bool
    {
        $until = $this->validUntil($tenant);

        if ($until === null) {
            return false;
        }

        return $until->isPast();
    }

    public function validUntil(Tenant $tenant): ?Carbon
    {
        $raw = is_array($tenant->settings) ? ($tenant->settings['valid_until'] ?? null) : null;
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->endOfDay();
        } catch (Throwable) {
            return null;
        }
    }
}
