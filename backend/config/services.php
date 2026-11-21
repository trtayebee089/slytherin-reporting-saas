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

    // Ask the Data wording (App\Services\Ask\OpenAiAskModel). Without a key the rule engine answers.
    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
        'organization' => env('OPENAI_ORGANIZATION'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'timeout' => (int) env('OPENAI_TIMEOUT', 30),
    ],

    // Meta Marketing API (App\Services\Integrations\Meta). One System User token from the agency's
    // Business Manager, with ads_read on every client ad account; each client's ad account IDs are
    // set with `php artisan meta:connect`. Without a token, meta:sync does nothing.
    'meta' => [
        'token' => env('META_ACCESS_TOKEN'),
        'graph_version' => env('META_GRAPH_VERSION', 'v24.0'),
        'base_url' => env('META_GRAPH_URL', 'https://graph.facebook.com'),
        // Each run fetches again this many days back: Meta keeps attributing purchases to past
        // days for up to 28 days (7-day click / 1-day view, plus delayed conversions)
        'lookback_days' => (int) env('META_LOOKBACK_DAYS', 28),
        'timeout' => (int) env('META_TIMEOUT', 60),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
