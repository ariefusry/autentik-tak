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

    'fastapi' => [
        'url' => env('FASTAPI_URL'),
        'token' => env('FASTAPI_TOKEN'),
    ],

    // Similarity from which two texts count as the same font. In tests with 20 fonts, 0.7
    // accepted every pair in the same font and 3 to 10% of the pairs in different fonts (FastAPI/evaluation).
    'fonts' => [
        'match' => (float) env('FONT_MATCH', 0.7),
    ],

    // Every external check spends search and AI quota. 0 means no limit.
    'external_checks' => [
        'per_hour' => (int) env('EXTERNAL_CHECKS_PER_HOUR', 0),
        'site_per_day' => (int) env('EXTERNAL_CHECKS_SITE_PER_DAY', 0),
    ],

];
