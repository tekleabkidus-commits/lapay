<?php

declare(strict_types=1);

return [
    'name' => env('BRAND_NAME', 'Lala Pay'),
    'demo' => (bool) env('LALAPAY_DEMO', false),
    'demo_key' => env('LALAPAY_DEMO_KEY'),
    // Everybody may try the demo: one-tap sign-in, no codes, no key. See OpenDemo.
    'demo_open' => (bool) env('LALAPAY_DEMO_OPEN', false),
    // Another sign-in name and password for the first demo administrator. The 6-digit code stays.
    'demo_admin' => ['login' => env('LALAPAY_DEMO_ADMIN_LOGIN'), 'password' => env('LALAPAY_DEMO_ADMIN_PASSWORD')],
    // Only on a copy made for a load test: allows `lalapay:load-world`.
    'load_test' => (bool) env('LALAPAY_LOAD_TEST', false),
    // Lets a monitoring service read /internal/health/deep and /internal/metrics.
    'internal_key' => env('INTERNAL_KEY'),

    // Public addresses. Empty means "the same address as APP_URL"; set them when the real domain exists.
    'urls' => [
        'app' => env('APP_URL', 'http://localhost'),
        'checkout' => env('CHECKOUT_URL'),
        'api' => env('API_URL'),
    ],
    'contact' => ['email' => env('PUBLIC_CONTACT_EMAIL'), 'phone' => env('PUBLIC_CONTACT_PHONE')],
    // The website shows prices and legal claims only after the owner approved them.
    'website' => ['show_pricing' => (bool) env('WEBSITE_SHOW_PRICING', false), 'show_legal_claims' => (bool) env('WEBSITE_SHOW_LEGAL_CLAIMS', false)],

    // Platform defaults, used when neither the company nor the agent has a value. null = unlimited.
    'limits' => [
        'deposit_min' => '100.00', 'deposit_max' => '125000.00',
        'withdrawal_min' => '100.00', 'withdrawal_max' => '125000.00',
    ],

    'session' => [
        // seconds: [idle, absolute]
        'AGENT' => [12 * 3600, 7 * 86400],
        'TENANT' => [30 * 60, 12 * 3600],
        'SAAS' => [15 * 60, 8 * 3600],
    ],
    'auth' => ['max_failures' => 10, 'lock_minutes' => 15, 'reset_minutes' => 30, 'invite_hours' => 72, 'min_password' => 12, 'step_up_seconds' => 300],
    'checkout_ttl_seconds' => 1800,
    // In the standard connection the betting site has already taken the money when this page opens, so an unused one ends sooner.
    'withdrawal_page_seconds' => 900,
    'approval_hours' => 24,

    // Requests a minute. Many phones of one mobile network share one address, so an address may ask far more often than one player.
    'rates' => [
        'checkout_address' => (int) env('RATE_CHECKOUT_ADDRESS', 6000),
        'checkout_session' => 90,
        'provider_key' => (int) env('RATE_PROVIDER_KEY', 3000),
    ],

    'provider' => [
        'timeouts' => ['creditPlayer' => 8, 'holdWithdrawal' => 8, 'confirmWithdrawal' => 15, 'releaseWithdrawal' => 15, 'refundWithdrawal' => 15, 'reportPaymentResult' => 15, 'lookupPlayer' => 5, 'getTransactionStatus' => 5],
        'recovery_backoff' => [5, 15, 30, 60, 120, 300, 600],
        'circuit_failures' => 5,
        'circuit_open_seconds' => 60,
    ],

    'routing' => [
        // Starting values; editable per company.
        'deposit' => ['rank_weight' => 50, 'load_weight' => 25, 'fairness_weight' => 25, 'max_attempts' => 5],
        'withdrawal' => ['rank_weight' => 50, 'load_weight' => 25, 'fairness_weight' => 25, 'max_attempts' => 5],
    ],
    'ranking' => [
        'DEPOSIT' => ['median_time' => 25, 'p90_time' => 10, 'success_rate' => 25, 'pnf_rate' => 0, 'customized_rate' => 0, 'sla_miss' => 15, 'availability' => 15, 'unique_players' => 10],
        'WITHDRAWAL' => ['median_time' => 25, 'p90_time' => 10, 'success_rate' => 25, 'agent_caused' => 20, 'availability' => 10, 'unique_players' => 10],
        'confidence' => ['min_transactions' => 20, 'min_days' => 3, 'prior_weight' => 20, 'window_days' => 14, 'player_cap' => 3],
    ],
    'fraud' => [
        'windows_note' => 'Alert only. No rule ever blocks a person or moves money.',
    ],

    'presence' => ['store' => env('PRESENCE_STORE', env('CACHE_STORE', 'redis')), 'heartbeat_seconds' => 30],

    'media' => [
        'disk' => env('MEDIA_DISK', 'local'),
        'max_bytes' => 10 * 1024 * 1024,
        // clamd | hosted | basic. "basic" checks type and re-encodes pictures but has no virus engine: tests and demos only.
        'scanner' => env('MEDIA_SCANNER', 'basic'),
        'clamd' => ['host' => env('CLAMD_HOST', '127.0.0.1'), 'port' => (int) env('CLAMD_PORT', 3310)],
        'hosted' => ['url' => env('MEDIA_SCANNER_URL', 'https://eu.developer.attachmentav.com/v1/scan/sync/binary'), 'key' => env('MEDIA_SCANNER_KEY')],
    ],
    'alerts' => ['email' => env('ALERT_EMAIL'), 'telegram_token' => env('ALERT_TELEGRAM_TOKEN'), 'telegram_chat' => env('ALERT_TELEGRAM_CHAT')],
    'push' => ['public' => env('VAPID_PUBLIC_KEY'), 'private' => env('VAPID_PRIVATE_KEY'), 'subject' => env('VAPID_SUBJECT')],
    'db_app' => ['username' => env('DB_APP_USERNAME'), 'password' => env('DB_APP_PASSWORD')],
    'realtime_host' => env('REVERB_PUBLIC_HOST'),
    'trust_edge' => (bool) env('TRUST_EDGE_PROXY', false),
];
