<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/** Анализирует локальный файл и возвращает его размер, число строк и SHA-256. */
return static function (TaskContext $context, array $input): array {
    $path = (string) ($input['file'] ?? '');
    if ($path === '' || !is_file($path)) {
        throw new InvalidArgumentException("Input file does not exist: {$path}");
    }
    $context->progress(25, 'Reading file');
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException("Cannot read {$path}");
    }
    $context->progress(100, 'Analyzed');

    return [
        'path' => $path,
        'bytes' => strlen($contents),
        'lines' => substr_count($contents, "\n") + 1,
        'sha256' => hash('sha256', $contents),
    ];
};
