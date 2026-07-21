<?php

declare(strict_types=1);

// Тестовый заменитель avifenc проверяет точные параметры и записывает их в выходной файл.
$arguments = array_slice($argv, 1);
$expectedOptions = [
    '--min', '30',
    '--max', '45',
    '--speed', '3',
    '--jobs', '4',
    '--yuv', '420',
    '-d', '8',
    '--codec', 'aom',
];
if (count($arguments) !== count($expectedOptions) + 2
    || array_slice($arguments, 0, count($expectedOptions)) !== $expectedOptions) {
    fwrite(STDERR, 'Unexpected avifenc arguments: ' . json_encode($arguments, JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(2);
}

$sourcePath = $arguments[count($expectedOptions)];
$destinationPath = $arguments[count($expectedOptions) + 1];
if (!is_file($sourcePath) || !is_readable($sourcePath)) {
    fwrite(STDERR, "Fake avifenc source is not readable: {$sourcePath}" . PHP_EOL);
    exit(2);
}

$payload = json_encode([
    'options' => $expectedOptions,
    'source_path' => realpath($sourcePath),
    'source_sha256' => hash_file('sha256', $sourcePath),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
if (file_put_contents($destinationPath, $payload, LOCK_EX) === false) {
    fwrite(STDERR, "Fake avifenc cannot write: {$destinationPath}" . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Fake avifenc completed: {$sourcePath}" . PHP_EOL);
