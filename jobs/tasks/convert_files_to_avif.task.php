<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/**
 * Конвертирует список изображений системной командой avifenc, запуская отдельный
 * ограниченный по времени процесс для каждого файла.
 *
 * Вход: files (list<string> или путь к JSON-манифесту find_files.task), timeout_seconds,
 * avifenc_command (непустой list<string>, по умолчанию ['avifenc']).
 * Выход: manifest_path, manifest_filename, manifest_bytes, source_count, converted_count,
 * skipped_existing_count, timeout_seconds, encoder_command, encoder_options.
 */
return static function (TaskContext $context, array $input): array {
    // Этап 1. Нормализуем общие настройки запуска.
    // Тайм-аут применяется отдельно к каждому файлу. Команда задаётся списком аргументов,
    // чтобы при необходимости указать абсолютный путь, не собирая небезопасную shell-строку.
    $filesInput = $input['files'] ?? null;
    $timeoutSeconds = max(1, (int) ($input['timeout_seconds'] ?? 240));
    $avifencCommand = $input['avifenc_command'] ?? ['avifenc'];
    if (!is_array($avifencCommand) || !array_is_list($avifencCommand) || $avifencCommand === []) {
        throw new InvalidArgumentException('convert_files_to_avif.task avifenc_command must be a non-empty list.');
    }
    foreach ($avifencCommand as $argument) {
        if (!is_string($argument) || trim($argument) === '') {
            throw new InvalidArgumentException(
                'convert_files_to_avif.task avifenc_command must contain non-empty strings.',
            );
        }
    }

    // Параметры полностью повторяют проверенную команду из picsconverter.php.
    $avifencOptions = [
        '--min', '30',
        '--max', '45',
        '--speed', '3',
        '--jobs', '4',
        '--yuv', '420',
        '-d', '8',
        '--codec', 'aom',
    ];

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

    // Этап 4. Проверяем возможность запуска внешнего encoder.
    // Имя avifenc разрешается через PATH пользователя worker; cwd и расположение джобы не важны.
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

        // Мягкая остановка позволяет avifenc корректно закрыть открытые ресурсы, если процесс отвечает.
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
        $stdout = '';
        $stderr = '';
        $nonBlockingStdout = false;
        $nonBlockingStderr = false;

        try {
            // Этап 6.5. Запускаем avifenc напрямую массивом аргументов, без shell.
            // В итоге выполняется эквивалент команды из picsconverter.php:
            // avifenc --min 30 --max 45 --speed 3 --jobs 4 --yuv 420 -d 8 --codec aom <in> <out>
            $process = proc_open(
                [...$avifencCommand, ...$avifencOptions, $resolvedSourcePath, $temporaryPath],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                dirname($resolvedSourcePath),
            );
            if (!is_resource($process)) {
                throw new RuntimeException("convert_files_to_avif.task cannot start converter for: {$resolvedSourcePath}");
            }
            fclose($pipes[0]);
            unset($pipes[0]);
            // На production Linux неблокирующее чтение не даёт avifenc зависнуть при заполнении
            // буфера stdout/stderr. Если платформа не поддерживает режим, остаток читается после exit.
            $nonBlockingStdout = @stream_set_blocking($pipes[1], false);
            $nonBlockingStderr = @stream_set_blocking($pipes[2], false);

            // Этап 6.6. Наблюдаем за процессом до завершения, тайм-аута или отмены всей джобы.
            // hrtime() используется как монотонные часы и не зависит от перевода системного времени.
            $deadline = $startedAt + $timeoutSeconds * 1_000_000_000;
            $nextCancellationCheck = $startedAt + 1_000_000_000;
            while (true) {
                if ($nonBlockingStdout) { $stdout .= (string) stream_get_contents($pipes[1]); }
                if ($nonBlockingStderr) { $stderr .= (string) stream_get_contents($pipes[2]); }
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
        $stdout .= isset($pipes[1]) && is_resource($pipes[1]) ? (string) stream_get_contents($pipes[1]) : '';
        $stderr .= isset($pipes[2]) && is_resource($pipes[2]) ? (string) stream_get_contents($pipes[2]) : '';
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
        'encoder_command' => $avifencCommand,
        'encoder_options' => $avifencOptions,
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
        'encoder_command' => $avifencCommand,
        'encoder_options' => $avifencOptions,
    ];
};
