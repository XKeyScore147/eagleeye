<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'razorpay' => [
        // fake: local simulator (no network). live: api.razorpay.com
        'mode' => env('RAZORPAY_MODE', 'fake'),
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'base_url' => env('RAZORPAY_BASE_URL', 'https://api.razorpay.com/v1'),
    ],

    // Roxmint hosted UPI collections. Secrets come from the server's .env only and never reach pages or logs.
    'roxmint' => [
        // fake: local simulator (no network). live: the Roxmint API.
        'mode' => env('ROXMINT_MODE', 'fake'),
        'base_url' => env('ROXMINT_BASE_URL', 'https://roxmint.com/api/v2'),
        'api_secret' => env('ROXMINT_API_SECRET'),
        'webhook_secret' => env('ROXMINT_WEBHOOK_SECRET'),
        // Where Roxmint sends the customer after checkout. Defaults to this app's /wallet/recharge/return.
        'return_url' => env('ROXMINT_RETURN_URL'),
        'timeout_seconds' => (int) env('ROXMINT_TIMEOUT_SECONDS', 15),
        'webhook_tolerance_seconds' => (int) env('ROXMINT_WEBHOOK_TOLERANCE_SECONDS', 300),
        // After an attempt expires, keep checking it this long for a late payment.
        'late_payment_hours' => (int) env('ROXMINT_LATE_PAYMENT_HOURS', 72),
    ],

];
