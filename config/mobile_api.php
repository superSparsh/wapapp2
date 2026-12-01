<?php

declare(strict_types=1);

/**
 * Mobile / partner API rate limits (requests per minute).
 * Tune via .env without code changes.
 */
return [
    'rate_limits' => [
        // Login / OTP / refresh (per IP)
        'auth_per_minute' => (int) env('MOBILE_API_AUTH_PER_MINUTE', 15),

        // Authenticated mobile reads + polls (per access token)
        'api_per_minute' => (int) env('MOBILE_API_PER_MINUTE', 120),

        // Send message / template / media (per access token)
        'send_per_minute' => (int) env('MOBILE_API_SEND_PER_MINUTE', 30),

        // Partner Business API token routes
        'partner_per_minute' => (int) env('PARTNER_API_PER_MINUTE', 60),
    ],
];
