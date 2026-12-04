<?php

return [
    'enabled' => env('ERROR_BUCKET_ENABLED', false),

    'url' => rtrim((string) env('ERROR_BUCKET_URL', ''), '/'),

    'endpoint' => rtrim((string) env('ERROR_BUCKET_URL', ''), '/'),

    'token' => env('ERROR_BUCKET_TOKEN'),

    'project_id' => env('ERROR_BUCKET_PROJECT_ID'),

    'environment' => env('ERROR_BUCKET_ENV', env('APP_ENV', 'production')),

    'timeout' => (float) env('ERROR_BUCKET_TIMEOUT', 2.5),

    'connect_timeout' => (float) env('ERROR_BUCKET_CONNECT_TIMEOUT', 1.5),

    'release' => env('ERROR_BUCKET_RELEASE'),

    'auto_report_exceptions' => env('ERROR_BUCKET_AUTO_REPORT', true),

    'log_errors' => env('ERROR_BUCKET_LOG_ERRORS', true),

    'log_level' => env('ERROR_BUCKET_LOG_LEVEL', 'error'),

    'excluded_exceptions' => [
        // Laravel already skips its default $dontReport exceptions (ValidationException, NotFoundHttpException, etc.).
        // Add any extra exception classes here that should not be forwarded to Error Bucket.
    ],

    'scrub_keys' => [
        'password',
        'password_confirmation',
        'current_password',
        'passwd',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'secret',
        'client_secret',
        'api_key',
        'apikey',
        'authorization',
        'cookie',
        'set-cookie',
        'x-csrf-token',
        'x-xsrf-token',
        'credit_card',
        'card_number',
        'cvv',
        'cvc',
        'ssn',
        'pin',
        'private_key',
        'php_auth_pw',
    ],
];
