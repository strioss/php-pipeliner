<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/** Скачивает URL в рабочую директорию запуска и возвращает путь к созданному файлу. */
return static function (TaskContext $context, array $input): array {
    $url = (string) ($input['url'] ?? '');
    $timeout = max(1, (int) ($input['timeout'] ?? 60));
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('A valid URL is required.');
    }

    $context->progress(5, 'Downloading');
    $stream = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 1]]);
    $contents = @file_get_contents($url, false, $stream);
    if ($contents === false) {
        throw new RuntimeException("Cannot download {$url}");
    }

    $path = $context->workDirectory() . '/page.html';
    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        throw new RuntimeException("Cannot write {$path}");
    }
    $context->progress(100, 'Downloaded');

    return ['path' => $path, 'bytes' => strlen($contents), 'url' => $url];
};
