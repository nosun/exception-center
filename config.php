<?php

declare(strict_types=1);

// Laravel env() reads cached/Dotenv configuration; plain PHP consumers use getenv().
$env = static fn (string $key, mixed $default = null): mixed => function_exists('env')
    ? env($key, $default)
    : (($value = getenv($key)) === false ? $default : $value);

return [
    'enabled' => filter_var($env('EXCEPTION_CENTER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    // Preserve the deployed database transport until a project explicitly switches to SQS.
    'transport' => $env('EXCEPTION_CENTER_TRANSPORT', 'database'),
    'connection' => $env('EXCEPTION_CENTER_CONNECTION', 'trade_common'),
    'table' => 'exception_events',
    'project' => $env('EXCEPTION_CENTER_PROJECT', ''),
    'repository' => $env('EXCEPTION_CENTER_REPOSITORY', ''),
    'instance' => $env('EXCEPTION_CENTER_INSTANCE', ''),
    'environment' => $env('EXCEPTION_CENTER_ENVIRONMENT', $env('APP_ENV', 'production')),
    'source_version' => $env('EXCEPTION_CENTER_SOURCE_VERSION'),
    'notification_window_minutes' => (int) $env('EXCEPTION_CENTER_NOTIFICATION_WINDOW_MINUTES', 10),
    'retention_days' => (int) $env('EXCEPTION_CENTER_RETENTION_DAYS', 90),
    'routes' => [],
    'sqs' => [
        'consume_enabled' => filter_var($env('EXCEPTION_CENTER_SQS_CONSUME_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'region' => $env('EXCEPTION_CENTER_SQS_REGION', ''),
        'queue_url' => $env('EXCEPTION_CENTER_SQS_QUEUE_URL', ''),
        'wait_seconds' => (int) $env('EXCEPTION_CENTER_SQS_WAIT_SECONDS', 20),
        'visibility_seconds' => (int) $env('EXCEPTION_CENTER_SQS_VISIBILITY_SECONDS', 120),
        'connect_timeout_ms' => (int) $env('EXCEPTION_CENTER_CONNECT_TIMEOUT_MS', 500),
        'send_timeout_ms' => (int) $env('EXCEPTION_CENTER_SEND_TIMEOUT_MS', 1000),
        'credentials' => [
            'file' => $env('EXCEPTION_CENTER_AWS_CREDENTIALS_FILE'),
            'profile' => $env('EXCEPTION_CENTER_AWS_PROFILE'),
            'key' => $env('EXCEPTION_CENTER_AWS_ACCESS_KEY_ID'),
            'secret' => $env('EXCEPTION_CENTER_AWS_SECRET_ACCESS_KEY'),
            'token' => $env('EXCEPTION_CENTER_AWS_SESSION_TOKEN'),
            'role_arn' => $env('EXCEPTION_CENTER_AWS_ROLE_ARN'),
            'external_id' => $env('EXCEPTION_CENTER_AWS_ROLE_EXTERNAL_ID'),
        ],
    ],
];
