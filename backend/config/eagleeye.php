<?php

return [
    'policies' => [
        'terms_version' => env('EAGLEEYE_TERMS_VERSION', '2026-11'),
        'privacy_version' => env('EAGLEEYE_PRIVACY_VERSION', '2026-11'),
    ],

    'otp' => [
        'length' => 6,
        'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 10),
        'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
        'resend_cooldown_seconds' => (int) env('OTP_RESEND_COOLDOWN', 60),
        'max_sends_per_hour' => (int) env('OTP_MAX_SENDS_PER_HOUR', 5),
        // Only honoured when APP_ENV=local or testing: makes every OTP this fixed code.
        'fixed_code_for_local' => env('OTP_FIXED_CODE'),
    ],

    'documents' => [
        'disk' => env('ID_DOCUMENT_DISK', 'private'),
        'max_kb' => (int) env('ID_DOCUMENT_MAX_KB', 5120),
        'mimes' => ['jpg', 'jpeg', 'png', 'pdf', 'heic'],
        'retention_days_after_decision' => (int) env('ID_DOCUMENT_RETENTION_DAYS', 365),
    ],

    'verification' => [
        // sync: run the provider call in the request (simple local setup).
        // queue: dispatch to the "verifications" queue; clients poll GET /runs/{reference}.
        'dispatch' => env('VERIFICATION_DISPATCH', 'sync'),
        // mock | test | production — selects which credential/transport each check uses.
        'environment' => env('VERIFICATION_ENVIRONMENT', 'mock'),
        'result_retention_days' => (int) env('VERIFICATION_RESULT_RETENTION_DAYS', 90),
        'stale_pending_minutes' => 5,
        'stale_processing_minutes' => 10,
    ],

    'provider_http' => [
        // Credit bureau reports can be large and slow: allow up to 60 s and 5 MB by default.
        'max_timeout_seconds' => (int) env('PROVIDER_MAX_TIMEOUT_SECONDS', 60),
        'default_timeout_seconds' => 15,
        'max_response_bytes' => (int) env('PROVIDER_MAX_RESPONSE_BYTES', 5 * 1024 * 1024),
        'max_redirects' => 2,
        // Global allowlist in addition to each credential's allowed_hosts. Comma separated.
        'approved_hosts' => array_filter(array_map('trim', explode(',', (string) env('PROVIDER_APPROVED_HOSTS', '')))),
    ],

    'recharge' => [
        // Which gateway new recharges use: razorpay | roxmint. A super admin can change it in Settings → Payments.
        'provider' => env('PAYMENT_PROVIDER', 'razorpay'),
        'min_paise' => (int) env('RECHARGE_MIN_PAISE', 10000),     // ₹100
        'max_paise' => (int) env('RECHARGE_MAX_PAISE', 10000000),  // ₹1,00,000
        'presets_paise' => [50000, 100000, 250000, 500000],
        'pending_expiry_hours' => 24,
    ],

    'manual_credit' => [
        'max_paise' => (int) env('MANUAL_CREDIT_MAX_PAISE', 50000000),
        'methods' => ['bank_transfer' => 'Bank Transfer', 'promotional_credit' => 'Promotional Credit', 'billing_correction' => 'Billing Correction'],
    ],

    'notifications' => [
        'sms_driver' => env('SMS_DRIVER', 'log'),     // log | http
        'email_driver' => env('EMAIL_DRIVER', 'log'), // log | mail
        'notify_on_rejection' => (bool) env('NOTIFY_ON_REJECTION', true),
        'sms_http' => [
            'url' => env('SMS_HTTP_URL'),
            'method' => env('SMS_HTTP_METHOD', 'POST'),
            'auth_header' => env('SMS_HTTP_AUTH_HEADER', 'Authorization'),
            'auth_value' => env('SMS_HTTP_AUTH_VALUE'),
            'sender_id' => env('SMS_SENDER_ID', 'EAGLEI'),
            // JSON body template. {{to}}, {{message}}, {{sender}} are substituted.
            'body_template' => env('SMS_HTTP_BODY_TEMPLATE', '{"to":"{{to}}","message":"{{message}}","sender":"{{sender}}"}'),
        ],
    ],

    'admin' => [
        // Staff two-factor until a super admin picks one in Settings → Team: off | email | whatsapp | authenticator
        'two_factor_default' => env('ADMIN_2FA_DEFAULT', 'off'),
    ],
];
