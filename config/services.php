<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'brevo' => [
        'key' => env('BREVO_API_KEY'),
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

    // Used server-side only: resolves bank account names during shop verification (free endpoint).
    // Where "refund needed" alerts go
    'orders' => [
        'alert_email' => env('ORDER_ALERT_EMAIL'),
        // Percentage of each sale the platform keeps
        'commission_percent' => env('COMMISSION_PERCENT', 0),
    ],

    'paystack' => [
        'secret' => env('PAYSTACK_SECRET_KEY'),
        // Only if Paystack shows a separate webhook signing secret; otherwise the secret key above is used
        'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
        'checkout_enabled' => env('PAYSTACK_CHECKOUT_ENABLED', false),
        'active_mode' => env('PAYSTACK_ACTIVE_MODE', 'test'),
        'test_secret' => env('PAYSTACK_TEST_SECRET_KEY'),
        'live_secret' => env('PAYSTACK_LIVE_SECRET_KEY'),
        'test_webhook_secret' => env('PAYSTACK_TEST_WEBHOOK_SECRET'),
        'live_webhook_secret' => env('PAYSTACK_LIVE_WEBHOOK_SECRET'),
    ],

];
