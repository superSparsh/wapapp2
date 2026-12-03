<?php

declare(strict_types=1);

namespace App\Domains\Automation\Support;

use App\Domains\Admin\Support\AdminSession;

/**
 * Temporary gate for Create with AI (dev preview).
 * Show only when an admin is logged-in-as an allowlisted tenant.
 */
final class AutomationAiCreateGate
{
    public static function allows(?string $tenantId = null): bool
    {
        $tenantId = $tenantId ?? (tenancy()->initialized ? (string) tenant('id') : '');
        if ($tenantId === '') {
            return false;
        }

        $allowed = array_values(array_filter(
            (array) config('automation-ai.preview_tenant_ids', []),
            static fn ($id): bool => is_string($id) && $id !== '',
        ));

        if ($allowed === [] || ! in_array($tenantId, $allowed, true)) {
            return false;
        }

        if (! (bool) config('automation-ai.require_admin_impersonation', true)) {
            return true;
        }

        $impersonation = AdminSession::impersonation();
        if ($impersonation === null) {
            return false;
        }

        return (string) ($impersonation['tenant_id'] ?? '') === $tenantId;
    }
}
