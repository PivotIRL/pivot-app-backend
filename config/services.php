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

    'revenuecat' => [
        'webhook_secret' => env('REVENUECAT_WEBHOOK_SECRET'),
        'secret_key' => env('REVENUECAT_SECRET_KEY'),
        'api_key'    => env('REVENUECAT_SECRET_API_KEY'),
        'project_id' => env('REVENUECAT_PROJECT_ID'),
        'api_url'    => env('REVENUECAT_API_URL', 'https://api.revenuecat.com/v2'),
    ],

    'google' => [
        'client_ids' => array_filter([
            env('GOOGLE_WEB_CLIENT_ID'),
            env('GOOGLE_ANDROID_CLIENT_ID'),
            env('GOOGLE_IOS_CLIENT_ID'),
        ]),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
    ],

    // App Store Connect API (Sales Reports). Separate from Sign in with Apple above.
    'app_store_connect' => [
        'url' => env('APP_STORE_CONNECT_URL') ?: 'https://api.appstoreconnect.apple.com',
        'key_id' => env('APP_STORE_CONNECT_KEY_ID'),
        'issuer_id' => env('APP_STORE_CONNECT_ISSUER_ID'),
        'vendor_number' => env('APP_STORE_CONNECT_VENDOR_NUMBER'),
        'app_id' => env('APP_STORE_CONNECT_APP_ID'),
        'key_path' => (function () {
            $path = env('APP_STORE_CONNECT_KEY_PATH');

            if (! $path) {
                return storage_path('app/private/apple/AuthKey_'.env('APP_STORE_CONNECT_KEY_ID').'.p8');
            }

            $isAbsolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path);

            return $isAbsolute ? $path : base_path($path);
        })(),
    ],

    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'credentials' => (function () {
            $path = env('FIREBASE_CREDENTIALS_PATH');

            if (! $path) {
                return storage_path('app/firebase-credentials.json');
            }

            $isAbsolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path);

            return $isAbsolute ? $path : base_path($path);
        })(),
    ],
];
