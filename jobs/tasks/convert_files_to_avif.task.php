<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/*
 * Режим одиночной конвертации.
 *
 * Основная callable-таска ниже запускает этот же файл новым PHP-процессом с флагом
 * --convert-one. Отдельный процесс нужен для настоящего тайм-аута на одно изображение:
 * если GD или AVIF-encoder зависнет, родительская таска сможет завершить только этот процесс.
 * Использование текущего __FILE__ не привязывает таску к cwd или корневому bin/, поэтому
 * внешнюю джобу можно переносить вместе с соседней директорией tasks/.
 */
if (PHP_SAPI === 'cli' && ($argv[1] ?? null) === '--convert-one') {
    // Этап 1. Проверяем внутренний CLI-контракт: источник, временный файл назначения и качество.
    if ($argc !== 5) {
        fwrite(STDERR, "Usage: php convert_files_to_avif.task.php --convert-one <source> <destination> <quality>\n");
        exit(2);
    }

    $sourcePath = (string) $argv[2];
    $destinationPath = (string) $argv[3];
    $quality = filter_var($argv[4], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 100],
    ]);

    // Этап 2. Отбрасываем некорректные параметры до чтения и декодирования изображения.
    if ($quality === false) {
        fwrite(STDERR, "AVIF quality must be an integer from 0 to 100.\n");
        exit(2);
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imageavif')) {
        fwrite(STDERR, "PHP ext-gd with AVIF support is required.\n");
        exit(2);
    }
    if (!is_file($sourcePath) || !is_readable($sourcePath)) {
        fwrite(STDERR, "Source image is not readable: {$sourcePath}\n");
        exit(2);
    }
    if ($sourcePath === $destinationPath) {
        fwrite(STDERR, "Source and destination paths must be different.\n");
        exit(2);
    }

    // Этап 3. Читаем исходник и просим GD определить формат по содержимому, а не по расширению.
    $contents = @file_get_contents($sourcePath);
    if ($contents === false) {
        fwrite(STDERR, "Cannot read source image: {$sourcePath}\n");
        exit(1);
    }
    $image = @imagecreatefromstring($contents);
    unset($contents);
    if ($image === false) {
        fwrite(STDERR, "Unsupported or invalid source image: {$sourcePath}\n");
        exit(1);
    }

    // Этап 4. Сохраняем альфа-канал и кодируем изображение во временный AVIF-файл.
    // Родительская таска ещё не публикует этот путь как окончательный результат.
    try {
        imagealphablending($image, true);
        imagesavealpha($image, true);
        if (!@imageavif($image, $destinationPath, $quality)) {
            fwrite(STDERR, "Cannot encode AVIF image: {$sourcePath}\n");
            exit(1);
        }
    } finally {
        imagedestroy($image);
    }

    // Этап 5. Проверяем, что encoder действительно создал непустой файл, и завершаем процесс.
    $bytes = @filesize($destinationPath);
    if ($bytes === false || $bytes <= 0) {
        fwrite(STDERR, "AVIF encoder did not create a non-empty file: {$destinationPath}\n");
        exit(1);
    }

    fwrite(STDOUT, "Converted {$sourcePath} to AVIF ({$bytes} bytes).\n");
    exit(0);
}

/**
 * Конвертирует список изображений в AVIF отдельным ограниченным по времени процессом на файл.
 *
 * Вход: files (list<string> или путь к JSON-манифесту find_files.task), timeout_seconds, quality.
 * Выход: manifest_path, manifest_filename, manifest_bytes, source_count, converted_count,
 * skipped_existing_count, timeout_seconds, quality.
 */
return static function (TaskContext $context, array $input): array {
    // Этап 1. Нормализуем общие настройки запуска.
    // Тайм-аут применяется отдельно к каждому файлу, а качество ограничивается диапазоном GD 0..100.
    $filesInput = $input['files'] ?? null;
    $timeoutSeconds = max(1, (int) ($input['timeout_seconds'] ?? 240));
    $quality = max(0, min(100, (int) ($input['quality'] ?? 80)));

    // Этап 2. Получаем список файлов.
    // Для небольшого набора разрешён прямой list<string>; большой список передаётся путём
    // к JSON-манифесту find_files.task, чтобы не хранить тысячи путей целиком в Redis.
    if (is_string($filesInput)) {
        if ($filesInput === '' || !is_file($filesInput) || !is_readable($filesInput)) {
            throw new InvalidArgumentException("convert_files_to_avif.task manifest is not readable: {$filesInput}");
        }
        $manifestContents = file_get_contents($filesInput);
        if ($manifestContents === false) {
            throw new RuntimeException("convert_files_to_avif.task cannot read manifest: {$filesInput}");
        }
        $manifest = json_decode($manifestContents, true, 512, JSON_THROW_ON_ERROR);
        $files = is_array($manifest) ? ($manifest['files'] ?? null) : null;
    } else {
        $files = $filesInput;
    }

    if (!is_array($files) || !array_is_list($files)) {
        throw new InvalidArgumentException(
            'convert_files_to_avif.task files must be a list of paths or a find_files.task manifest path.',
        );
    }

    // Этап 3. Проверяем каждый элемент и удаляем дубликаты с сохранением исходного порядка.
    // Один и тот же путь не должен дважды запускать encoder или дважды учитываться в отчёте.
    $uniqueFiles = [];
    foreach ($files as $file) {
        if (!is_string($file) || trim($file) === '') {
            throw new InvalidArgumentException('convert_files_to_avif.task files must contain non-empty strings.');
        }
        $uniqueFiles[$file] = true;
    }
    $files = array_keys($uniqueFiles);

    // Этап 4. Сохраняем путь именно к текущему task-файлу: дочерний режим --convert-one
    // будет работать и для таски из /srv/site/job/tasks/, независимо от каталога Pipeliner.
    $converterPath = __FILE__;
    if (!function_exists('proc_open')) {
        throw new RuntimeException('convert_files_to_avif.task requires proc_open().');
    }

    /**
     * Завершает дочерний encoder.
     * Сначала отправляется обычный сигнал завершения и даётся одна секунда на освобождение
     * ресурсов; если процесс не остановился, отправляется принудительный сигнал.
     */
    $terminate = static function ($process): void {
        $status = proc_get_status($process);
        if (!$status['running']) { return; }

        // Мягкая остановка позволяет GD корректно закрыть открытые ресурсы, если процесс отвечает.
        proc_terminate($process);
        $deadline = hrtime(true) + 1_000_000_000;
        do {
            usleep(50_000);
            $status = proc_get_status($process);
        } while ($status['running'] && hrtime(true) < $deadline);

        if ($status['running']) {
            // Принудительная остановка нужна при зависшем encoder или игнорировании первого сигнала.
            proc_terminate($process, 9);
        }
    };

    // Этап 5. Проверяем отмену до начала работы и подготавливаем итоговые счётчики и отчёт.
    $context->throwIfCancellationRequested();
    $context->progress(5, sprintf('Preparing to convert %d files', count($files)));
    $processed = [];
    $convertedCount = 0;
    $skippedExistingCount = 0;
    $totalFiles = count($files);

    foreach ($files as $index => $sourcePath) {
        // Этап 6.1. Перед каждым файлом обрабатываем отмену и проверяем доступность исходника.
        $context->throwIfCancellationRequested();
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new InvalidArgumentException("convert_files_to_avif.task source is not readable: {$sourcePath}");
        }

        $resolvedSourcePath = realpath($sourcePath);
        if ($resolvedSourcePath === false) {
            throw new RuntimeException("convert_files_to_avif.task cannot resolve source path: {$sourcePath}");
        }

        // Этап 6.2. К полному имени исходника добавляется .avif:
        // photo.jpg -> photo.jpg.avif. Существующий путь нельзя изменять или перезаписывать.
        $outputPath = $resolvedSourcePath . '.avif';
        if (file_exists($outputPath) || is_link($outputPath)) {
            // Готовый файл уже существует: фиксируем пропуск и сразу переходим к следующему исходнику.
            $outputBytes = is_file($outputPath) ? filesize($outputPath) : false;
            $processed[] = [
                'status' => 'skipped_existing',
                'source_path' => $resolvedSourcePath,
                'output_path' => $outputPath,
                'output_bytes' => $outputBytes === false ? null : $outputBytes,
                'duration_seconds' => 0.0,
            ];
            $skippedExistingCount++;
            $progress = 5 + (int) floor(($index + 1) / max(1, $totalFiles) * 80);
            $context->progress($progress, sprintf(
                'Processed %d of %d files; skipped existing AVIF',
                $index + 1,
                $totalFiles,
            ));
            continue;
        }

        // Этап 6.3. Encoder пишет рядом с итоговым файлом во временный путь.
        // Одинаковая файловая система позволяет затем опубликовать результат атомарно.
        $temporaryPath = tempnam(dirname($outputPath), '.pipeliner-avif-');
        if ($temporaryPath === false) {
            throw new RuntimeException("convert_files_to_avif.task cannot create a temporary file near: {$outputPath}");
        }

        // Этап 6.4. Инициализируем состояние одной попытки конвертации и монотонный таймер.
        $process = null;
        $pipes = [];
        $startedAt = hrtime(true);
        $timedOut = false;
        $lastStatus = null;
        $executionError = null;

        try {
            // Этап 6.5. Запускаем текущий task-файл напрямую массивом аргументов, без shell.
            // stdout/stderr остаются короткими служебными потоками и читаются после завершения.
            $process = proc_open(
                [PHP_BINARY, $converterPath, '--convert-one', $resolvedSourcePath, $temporaryPath, (string) $quality],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                dirname($converterPath),
            );
            if (!is_resource($process)) {
                throw new RuntimeException("convert_files_to_avif.task cannot start converter for: {$resolvedSourcePath}");
            }
            fclose($pipes[0]);
            unset($pipes[0]);

            // Этап 6.6. Наблюдаем за процессом до завершения, тайм-аута или отмены всей джобы.
            // hrtime() используется как монотонные часы и не зависит от перевода системного времени.
            $deadline = $startedAt + $timeoutSeconds * 1_000_000_000;
            $nextCancellationCheck = $startedAt + 1_000_000_000;
            while (true) {
                $lastStatus = proc_get_status($process);
                if (!$lastStatus['running']) { break; }

                $now = hrtime(true);
                if ($now >= $deadline) {
                    // Лимит относится только к текущему файлу; зависший encoder останавливается.
                    $timedOut = true;
                    $terminate($process);
                    break;
                }
                if ($now >= $nextCancellationCheck) {
                    // Redis не опрашивается в каждом 100-миллисекундном цикле: достаточно раза в секунду.
                    $context->throwIfCancellationRequested();
                    $nextCancellationCheck = $now + 1_000_000_000;
                }
                usleep(100_000);
            }
        } catch (Throwable $error) {
            // При любой ошибке, включая запрос отмены, дочерний процесс не должен пережить таску.
            $executionError = $error;
            if (is_resource($process)) { $terminate($process); }
        }

        // Этап 6.7. После остановки процесса собираем диагностический вывод, закрываем pipe
        // и определяем exit code. Эти данные попадут в исключение и stderr-лог таски при ошибке.
        $stdout = isset($pipes[1]) && is_resource($pipes[1]) ? stream_get_contents($pipes[1]) : '';
        $stderr = isset($pipes[2]) && is_resource($pipes[2]) ? stream_get_contents($pipes[2]) : '';
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) { fclose($pipe); }
        }
        $closeCode = is_resource($process) ? proc_close($process) : -1;
        $exitCode = is_array($lastStatus) && $lastStatus['exitcode'] !== -1
            ? (int) $lastStatus['exitcode']
            : $closeCode;

        // Этап 6.8. Во всех неуспешных сценариях удаляем частичный временный AVIF.
        // Следующие файлы не запускаются: исключение переведёт текущую джобу в blocked.
        if ($executionError !== null) {
            if (file_exists($temporaryPath) && !unlink($temporaryPath)) {
                throw new RuntimeException(
                    "convert_files_to_avif.task failed and cannot remove temporary file: {$temporaryPath}",
                    0,
                    $executionError,
                );
            }
            throw $executionError;
        }
        if ($timedOut) {
            if (file_exists($temporaryPath) && !unlink($temporaryPath)) {
                throw new RuntimeException(
                    "convert_files_to_avif.task timed out and cannot remove temporary file: {$temporaryPath}",
                );
            }
            throw new RuntimeException(
                "convert_files_to_avif.task exceeded {$timeoutSeconds} seconds for: {$resolvedSourcePath}",
            );
        }
        $temporaryBytes = is_file($temporaryPath) ? filesize($temporaryPath) : false;
        if ($exitCode !== 0 || $temporaryBytes === false || $temporaryBytes <= 0) {
            if (file_exists($temporaryPath) && !unlink($temporaryPath)) {
                throw new RuntimeException(
                    "convert_files_to_avif.task converter failed and cannot remove temporary file: {$temporaryPath}",
                );
            }
            $details = trim((string) $stderr);
            if ($details === '') { $details = trim((string) $stdout); }
            if (strlen($details) > 4096) { $details = substr($details, 0, 4096) . '...'; }
            throw new RuntimeException(sprintf(
                'convert_files_to_avif.task converter failed with exit code %d for %s: %s',
                $exitCode,
                $resolvedSourcePath,
                $details,
            ));
        }

        // Этап 6.9. Публикуем полностью готовый AVIF через жёсткую ссылку.
        // link() атомарен и, в отличие от rename(), никогда не заменяет существующий путь.
        // Это также закрывает гонку: другой процесс мог создать outputPath уже во время конвертации.
        if (!@link($temporaryPath, $outputPath)) {
            if (file_exists($outputPath) || is_link($outputPath)) {
                // Победил другой процесс: наш временный результат удаляется, существующий не меняется.
                if (!unlink($temporaryPath)) {
                    throw new RuntimeException(
                        "convert_files_to_avif.task cannot remove unpublished temporary file: {$temporaryPath}",
                    );
                }
                $outputBytes = is_file($outputPath) ? filesize($outputPath) : false;
                $processed[] = [
                    'status' => 'skipped_existing',
                    'source_path' => $resolvedSourcePath,
                    'output_path' => $outputPath,
                    'output_bytes' => $outputBytes === false ? null : $outputBytes,
                    'duration_seconds' => round((hrtime(true) - $startedAt) / 1_000_000_000, 3),
                ];
                $skippedExistingCount++;
                $progress = 5 + (int) floor(($index + 1) / max(1, $totalFiles) * 80);
                $context->progress($progress, sprintf(
                    'Processed %d of %d files; skipped existing AVIF',
                    $index + 1,
                    $totalFiles,
                ));
                continue;
            }
            // Если итогового пути нет, link() завершился другой файловой ошибкой — скрывать её нельзя.
            unlink($temporaryPath);
            throw new RuntimeException("convert_files_to_avif.task cannot publish output file: {$outputPath}");
        }
        if (!unlink($temporaryPath)) {
            // После успешного link() оба имени указывают на одни данные; временное имя больше не нужно.
            throw new RuntimeException("convert_files_to_avif.task cannot remove published temporary file: {$temporaryPath}");
        }

        // Этап 6.10. Проверяем опубликованный файл, добавляем его метаданные в отчёт и обновляем прогресс.
        $outputBytes = filesize($outputPath);
        if ($outputBytes === false) {
            throw new RuntimeException("convert_files_to_avif.task cannot determine output size: {$outputPath}");
        }
        $processed[] = [
            'status' => 'converted',
            'source_path' => $resolvedSourcePath,
            'output_path' => $outputPath,
            'output_bytes' => $outputBytes,
            'duration_seconds' => round((hrtime(true) - $startedAt) / 1_000_000_000, 3),
        ];
        $convertedCount++;

        $progress = 5 + (int) floor(($index + 1) / max(1, $totalFiles) * 80);
        $context->progress($progress, sprintf('Converted %d of %d files', $index + 1, $totalFiles));
    }

    // Этап 7. Формируем сводный JSON: отдельно считаются новые AVIF и ранее существовавшие файлы,
    // а массив files хранит статус, пути, размер и длительность обработки каждого исходника.
    $context->progress(90, 'Writing conversion manifest');
    $resultManifest = [
        'source_count' => $totalFiles,
        'converted_count' => $convertedCount,
        'skipped_existing_count' => $skippedExistingCount,
        'timeout_seconds' => $timeoutSeconds,
        'quality' => $quality,
        'files' => $processed,
    ];
    $json = json_encode(
        $resultManifest,
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ) . PHP_EOL;
    $manifestFilename = 'converted-files.json';
    $manifestPath = $context->workDirectory() . '/' . $manifestFilename;
    $temporaryManifestPath = tempnam($context->workDirectory(), 'converted-files-');
    if ($temporaryManifestPath === false) {
        throw new RuntimeException('convert_files_to_avif.task cannot create a temporary result manifest.');
    }

    // Этап 8. Сначала полностью записываем временный манифест в рабочей директории запуска,
    // затем заменяем прошлый converted-files.json. При retry отчёт всегда описывает последнюю попытку.
    try {
        if (file_put_contents($temporaryManifestPath, $json, LOCK_EX) === false) {
            throw new RuntimeException(
                "convert_files_to_avif.task cannot write temporary manifest: {$temporaryManifestPath}",
            );
        }
        if ((file_exists($manifestPath) || is_link($manifestPath)) && !unlink($manifestPath)) {
            throw new RuntimeException("convert_files_to_avif.task cannot replace manifest: {$manifestPath}");
        }
        if (!rename($temporaryManifestPath, $manifestPath)) {
            throw new RuntimeException("convert_files_to_avif.task cannot move manifest to: {$manifestPath}");
        }
    } catch (Throwable $error) {
        if ((file_exists($temporaryManifestPath) || is_link($temporaryManifestPath))
            && !unlink($temporaryManifestPath)) {
            throw new RuntimeException(
                "convert_files_to_avif.task failed and cannot remove temporary manifest: {$temporaryManifestPath}",
                0,
                $error,
            );
        }
        throw $error;
    }

    // Этап 9. Публикуем финальный прогресс, короткую строку в stdout-лог и небольшой результат
    // для Redis. Сам подробный список остаётся в файле и не раздувает Redis Hash запуска.
    $context->progress(100, sprintf(
        'Converted %d files; skipped %d existing files',
        $convertedCount,
        $skippedExistingCount,
    ));
    fwrite(STDOUT, sprintf(
        "[convert_files_to_avif.task] OK: converted %d files, skipped %d existing files; manifest: %s\n",
        $convertedCount,
        $skippedExistingCount,
        $manifestPath,
    ));

    return [
        'manifest_path' => $manifestPath,
        'manifest_filename' => $manifestFilename,
        'manifest_bytes' => strlen($json),
        'source_count' => $totalFiles,
        'converted_count' => $convertedCount,
        'skipped_existing_count' => $skippedExistingCount,
        'timeout_seconds' => $timeoutSeconds,
        'quality' => $quality,
    ];
};
