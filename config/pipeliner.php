<?php

declare(strict_types=1);

/** Читает обязательную строковую настройку окружения или возвращает значение по умолчанию. */
$env = static function (string $name, string $default): string {
    $value = getenv($name);

    return $value === false ? $default : $value;
};

/** Читает необязательную строковую настройку окружения, преобразуя пустое значение в null. */
$nullableEnv = static function (string $name): ?string {
    $value = getenv($name);

    return $value === false || $value === '' ? null : $value;
};

return [
    'redis' => [
        'socket' => $nullableEnv('PIPELINER_REDIS_SOCKET'),
        'host' => $env('PIPELINER_REDIS_HOST', '127.0.0.1'),
        'port' => (int) $env('PIPELINER_REDIS_PORT', '6379'),
        'username' => $nullableEnv('PIPELINER_REDIS_USERNAME'),
        'password' => $nullableEnv('PIPELINER_REDIS_PASSWORD'),
        'database' => (int) $env('PIPELINER_REDIS_DATABASE', '0'),
        'tls' => filter_var($env('PIPELINER_REDIS_TLS', '0'), FILTER_VALIDATE_BOOL),
        'connect_timeout' => (float) $env('PIPELINER_REDIS_CONNECT_TIMEOUT', '2.0'),
        'read_timeout' => (float) $env('PIPELINER_REDIS_READ_TIMEOUT', '5.0'),
        'prefix' => $env('PIPELINER_REDIS_PREFIX', 'pipeliner'),
    ],
    'paths' => [
        'jobs' => $env('PIPELINER_JOBS_DIRECTORY', PIPELINER_ROOT . '/jobs'),
        'runtime' => PIPELINER_ROOT . '/var/runs',
    ],
    'worker' => [
        'group' => $env('PIPELINER_WORKER_GROUP', 'pipeliner-workers'),
        'block_milliseconds' => (int) $env('PIPELINER_WORKER_BLOCK_MS', '5000'),
        'heartbeat_seconds' => (int) $env('PIPELINER_HEARTBEAT_SECONDS', '10'),
        'stale_after_seconds' => (int) $env('PIPELINER_STALE_AFTER_SECONDS', '60'),
        'cancel_poll_milliseconds' => (int) $env('PIPELINER_CANCEL_POLL_MS', '500'),
        'cancel_grace_seconds' => (int) $env('PIPELINER_CANCEL_GRACE_SECONDS', '3'),
        'task_log_max_bytes' => (int) $env('PIPELINER_TASK_LOG_MAX_BYTES', '10485760'),
        'task_log_max_archives' => (int) $env('PIPELINER_TASK_LOG_MAX_ARCHIVES', '5'),
    ],
    'cleanup' => [
        'delay_hours' => (int) $env('PIPELINER_CLEANUP_DELAY_HOURS', '24'),
        'batch_size' => (int) $env('PIPELINER_CLEANUP_BATCH_SIZE', '200'),
        'max_runs' => (int) $env('PIPELINER_CLEANUP_MAX_RUNS', '2000'),
        'lock_seconds' => (int) $env('PIPELINER_CLEANUP_LOCK_SECONDS', '3600'),
    ],
];
