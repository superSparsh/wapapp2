<?php

declare(strict_types=1);

return [
    /*
    | Development preview: Create with AI only for these tenant IDs,
    | and only while an admin is impersonating that customer.
    | Later this can move to Advanced plan feature flags.
    */
    'preview_tenant_ids' => array_values(array_filter(array_map(
        static fn (string $id): string => trim($id),
        explode(',', (string) env('AUTOMATION_AI_PREVIEW_TENANTS', 'tekkonnectpro-it-services-1945')),
    ))),

    'require_admin_impersonation' => (bool) env('AUTOMATION_AI_REQUIRE_ADMIN_IMPERSONATION', true),

    /*
    | Uses the platform Tittu Gateway key (services.tittu_gateway.api_key /
    | TITTU_GATEWAY_API_KEY). Not the tenant AI Assistant provider keys.
    */
    'model' => env('AUTOMATION_AI_MODEL', 'auto'),
];
