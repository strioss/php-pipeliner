<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/**
 * Заготовка файловой таски: принимает параметры и входной файл, выполняет обработку,
 * атомарно создаёт новый файл в рабочей директории и возвращает его путь следующему шагу.
 *
 * Вход: file, output_filename, max_input_bytes.
 * Выход: path, filename, bytes, source_path, source_bytes, word_count.
 */
return static function (TaskContext $context, array $input): array {
    $sourcePath = (string) ($input['file'] ?? '');
    $outputFilename = trim((string) ($input['output_filename'] ?? 'word-count.json'));
    $maxInputBytes = max(1, (int) ($input['max_input_bytes'] ?? 100 * 1024 * 1024));
    if ($sourcePath === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
        throw new InvalidArgumentException("count_words.task input file is not readable: {$sourcePath}");
    }
    // Разрешает простое имя файла из букв, цифр, точки, _ и -; запрещает пути и скрытые имена.
    if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $outputFilename) !== 1) {
        throw new InvalidArgumentException("count_words.task output_filename is invalid: {$outputFilename}");
    }

    $sourceBytes = filesize($sourcePath);
    if ($sourceBytes === false) { throw new RuntimeException("count_words.task cannot determine file size: {$sourcePath}"); }
    if ($sourceBytes > $maxInputBytes) {
        throw new RuntimeException("count_words.task refused {$sourcePath}: size {$sourceBytes} exceeds limit {$maxInputBytes} bytes");
    }

    $context->throwIfCancellationRequested();
    $context->progress(20, 'Reading source file');
    $contents = file_get_contents($sourcePath);
    if ($contents === false) { throw new RuntimeException("count_words.task cannot read file: {$sourcePath}"); }
    $context->throwIfCancellationRequested();

    // Считает непрерывные последовательности Unicode-букв, цифр и _ как отдельные слова.
    $wordCount = preg_match_all('/[\p{L}\p{N}_]+/u', $contents);
    if ($wordCount === false) { throw new RuntimeException("count_words.task input is not valid UTF-8: {$sourcePath}"); }

    $context->progress(70, "Counted {$wordCount} words");
    $result = [
        'source_path' => $sourcePath,
        'source_filename' => basename($sourcePath),
        'source_bytes' => $sourceBytes,
        'word_count' => $wordCount,
    ];
    $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    $outputPath = $context->workDirectory() . '/' . $outputFilename;
    $temporaryPath = tempnam($context->workDirectory(), 'word-count-');
    if ($temporaryPath === false) { throw new RuntimeException('count_words.task cannot create a temporary result file.'); }

    try {
        if (file_put_contents($temporaryPath, $json, LOCK_EX) === false) {
            throw new RuntimeException("count_words.task cannot write temporary result: {$temporaryPath}");
        }
        if ((file_exists($outputPath) || is_link($outputPath)) && !unlink($outputPath)) {
            throw new RuntimeException("count_words.task cannot replace result file: {$outputPath}");
        }
        if (!rename($temporaryPath, $outputPath)) {
            throw new RuntimeException("count_words.task cannot move result to: {$outputPath}");
        }
    } catch (Throwable $error) {
        if ((file_exists($temporaryPath) || is_link($temporaryPath)) && !unlink($temporaryPath)) {
            throw new RuntimeException("count_words.task failed and cannot remove temporary file: {$temporaryPath}", 0, $error);
        }
        throw $error;
    }

    $context->progress(100, "Result written to {$outputFilename}");
    fwrite(STDOUT, sprintf(
        "[count_words.task] OK: counted %d words in %s; result: %s\n",
        $wordCount,
        $sourcePath,
        $outputPath,
    ));

    return [
        'path' => $outputPath,
        'filename' => $outputFilename,
        'bytes' => strlen($json),
        ...$result,
    ];
};
