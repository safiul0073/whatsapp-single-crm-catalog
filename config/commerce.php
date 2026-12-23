<?php

return [
    'showcase_frontend_url' => env('ECOMMARCE_FRONTEND_URL'),
    'store_workspace_id' => env('COMMERCE_STORE_WORKSPACE_ID'),
    'store_key' => env('MARKETING_STORE_KEY'),
    'geoip' => [
        'url' => env('COMMERCE_GEOIP_URL', 'http://ip-api.com/json/{ip}?fields=countryCode,country,regionName,city'),
    ],
    // Live sales calls: a self-hosted coturn with `use-auth-secret`; credentials are minted per call.
    'live_sales' => [
        'turn_urls' => env('LIVE_SALES_TURN_URLS', ''),
        'turn_secret' => env('LIVE_SALES_TURN_SECRET', ''),
        'turn_ttl' => (int) env('LIVE_SALES_TURN_TTL', 3600),
        'ring_seconds' => (int) env('LIVE_SALES_RING_SECONDS', 45),
        'abandon_minutes' => (int) env('LIVE_SALES_ABANDON_MINUTES', 30),
        'payment_alert_minutes' => (int) env('LIVE_SALES_PAYMENT_ALERT_MINUTES', 30),
    ],
    'visit_retention_days' => (int) env('COMMERCE_VISIT_RETENTION_DAYS', 90),
];
