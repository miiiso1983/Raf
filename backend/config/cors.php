<?php

/*
 | CORS (Phase 7 security audit). Production lists the business and admin web origins in RAFGO_CORS_ORIGINS
 | (comma separated, OD-14 domains). Local development keeps "*" because the web apps use a dev proxy.
 | Bearer tokens are not cookies, so credentials are never allowed cross-origin.
 */
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('RAFGO_CORS_ORIGINS', '*'))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Accept-Language', 'Authorization', 'Content-Type', 'Idempotency-Key', 'X-RafGo-Context', 'X-Request-Id', 'X-Socket-Id'],
    'exposed_headers' => ['X-Request-Id', 'Content-Disposition'],
    'max_age' => 3600,
    'supports_credentials' => false,
];
