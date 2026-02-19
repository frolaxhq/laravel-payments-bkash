<?php

return [
    /*
    |--------------------------------------------------------------------------
    | bKash API Base URLs
    |--------------------------------------------------------------------------
    |
    | The base URL for the bKash Tokenized Checkout API. The sandbox URL is
    | used when the credential profile is "test" and the production URL is
    | used when the profile is "live" or "production".
    |
    */

    'sandbox_url' => env('BKASH_SANDBOX_URL', 'https://tokenized.sandbox.bka.sh/v1.2.0-beta'),

    'base_url' => env('BKASH_BASE_URL', 'https://tokenized.pay.bka.sh/v1.2.0-beta'),

    /*
    |--------------------------------------------------------------------------
    | Default Callback URL
    |--------------------------------------------------------------------------
    |
    | The callback URL where bKash will redirect the customer after payment.
    | This is used as a fallback when UrlsDTO::return is not provided.
    |
    */

    'callback_url' => env('BKASH_CALLBACK_URL'),

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    */

    'test' => [
        'username' => env('BKASH_TEST_USERNAME'),
        'password' => env('BKASH_TEST_PASSWORD'),
        'app_key' => env('BKASH_TEST_APP_KEY'),
        'app_secret' => env('BKASH_TEST_APP_SECRET'),
    ],

    'live' => [
        'username' => env('BKASH_LIVE_USERNAME'),
        'password' => env('BKASH_LIVE_PASSWORD'),
        'app_key' => env('BKASH_LIVE_APP_KEY'),
        'app_secret' => env('BKASH_LIVE_APP_SECRET'),
    ],
];
