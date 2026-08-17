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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'cashpay' => [
        'url'           => env('CASHPAY_URL'),
        'client_id'     => env('CASHPAY_CLIENT_ID'),
        'client_secret' => env('CASHPAY_CLIENT_SECRET'),
        'username'      => env('CASHPAY_USERNAME'),
        'password'      => env('CASHPAY_PASSWORD'),
        'login'         => env('CASHPAY_LOGIN'),
        'apikey'        => env('CASHPAY_API_KEY'),
        'apireference'  => env('CASHPAY_API_REFERENCE'),

        /*
         * Bound every provider call. A remote outage must not leave a PHP
         * worker waiting indefinitely.
         */
        'connect_timeout' => (int) env(
            'CASHPAY_CONNECT_TIMEOUT',
            5
        ),
        'timeout' => (int) env(
            'CASHPAY_TIMEOUT',
            15
        ),

        'redirect_url'  => env('APP_URL'),
    ],

];