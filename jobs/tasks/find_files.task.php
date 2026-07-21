<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/**
 * Рекурсивно ищет файлы по расширению и атомарно записывает JSON-манифест.
 *
 * Вход: path, extension.
 * Выход: manifest_path, manifest_filename, manifest_bytes, root_path, extension, file_count.
 * Символические ссылки не включаются в результат и не обходятся как каталоги.
 */
return static function (TaskContext $context, array $input): array {
    $inputPath = trim((string) ($input['path'] ?? ''));
    $extension = ltrim(trim((string) ($input['extension'] ?? '')), '.');

    if ($inputPath === '') {
        throw new InvalidArgumentException('find_files.task requires a non-empty path.');
    }
    if ($extension === '' || str_contains($extension, '/') || str_contains($extension, '\\')) {
        throw new InvalidArgumentException('find_files.task requires a file extension without path separators.');
    }

    $rootPath = realpath($inputPath);
    if ($rootPath === false || !is_dir($rootPath) || !is_readable($rootPath)) {
        throw new InvalidArgumentException("find_files.task directory is not readable: {$inputPath}");
    }

    $context->throwIfCancellationRequested();
    $context->progress(5, 'Scanning directories');

    $files = [];
    $visitedEntries = 0;
    $suffix = '.' . strtolower($extension);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY,
    );

    foreach ($iterator as $file) {
        $visitedEntries++;
        if ($visitedEntries % 256 === 0) {
            $context->throwIfCancellationRequested();
        }
        if ($visitedEntries % 4096 === 0) {
            $context->progress(50, sprintf('Scanned %d entries; found %d files', $visitedEntries, count($files)));
        }

        if (!$file->isFile() || $file->isLink()) {
            continue;
        }
        if (!str_ends_with(strtolower($file->getFilename()), $suffix)) {
            continue;
        }

        $resolvedPath = $file->getRealPath();
        if ($resolvedPath === false) {
            throw new RuntimeException("find_files.task cannot resolve file path: {$file->getPathname()}");
        }
        $files[] = $resolvedPath;
    }

    sort($files, SORT_STRING);
    $context->throwIfCancellationRequested();
    $context->progress(80, sprintf('Writing manifest with %d files', count($files)));

    $manifest = [
        'root_path' => $rootPath,
        'extension' => $extension,
        'file_count' => count($files),
        'files' => $files,
    ];
    $json = json_encode(
        $manifest,
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ) . PHP_EOL;

    $manifestFilename = 'found-files.json';
    $manifestPath = $context->workDirectory() . '/' . $manifestFilename;
    $temporaryPath = tempnam($context->workDirectory(), 'found-files-');
    if ($temporaryPath === false) {
        throw new RuntimeException('find_files.task cannot create a temporary manifest.');
    }

    try {
        if (file_put_contents($temporaryPath, $json, LOCK_EX) === false) {
            throw new RuntimeException("find_files.task cannot write temporary manifest: {$temporaryPath}");
        }
        if ((file_exists($manifestPath) || is_link($manifestPath)) && !unlink($manifestPath)) {
            throw new RuntimeException("find_files.task cannot replace manifest: {$manifestPath}");
        }
        if (!rename($temporaryPath, $manifestPath)) {
            throw new RuntimeException("find_files.task cannot move manifest to: {$manifestPath}");
        }
    } catch (Throwable $error) {
        if ((file_exists($temporaryPath) || is_link($temporaryPath)) && !unlink($temporaryPath)) {
            throw new RuntimeException(
                "find_files.task failed and cannot remove temporary manifest: {$temporaryPath}",
                0,
                $error,
            );
        }
        throw $error;
    }

    $context->progress(100, sprintf('Found %d files', count($files)));
    fwrite(STDOUT, sprintf(
        "[find_files.task] OK: found %d *.%s files in %s; manifest: %s\n",
        count($files),
        $extension,
        $rootPath,
        $manifestPath,
    ));

    return [
        'manifest_path' => $manifestPath,
        'manifest_filename' => $manifestFilename,
        'manifest_bytes' => strlen($json),
        'root_path' => $rootPath,
        'extension' => $extension,
        'file_count' => count($files),
    ];
};
