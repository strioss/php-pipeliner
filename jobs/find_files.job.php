#!/usr/bin/env php
<?php

declare(strict_types=1);

use function Pipeliner\job;
use function Pipeliner\result;
use function Pipeliner\task;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * Таски джобы:
 * 1. find_files.task
 * 2. convert_files_to_avif.task
 *
 * Назначение:
 * - find_files.task рекурсивно ищет файлы с указанным расширением;
 * - результат поиска записывается в JSON-манифест в рабочей директории запуска;
 * - convert_files_to_avif.task читает список из манифеста и преобразует каждый файл в AVIF;
 * - AVIF-файл публикуется рядом с исходным как <исходное-имя>.<расширение>.avif;
 * - существующий AVIF не перезаписывается и учитывается как пропущенный;
 * - на каждый файл действует отдельный настраиваемый тайм-аут.
 *
 * Порядок выполнения:
 * 1. find_files.task выполняет полный обход каталога и создаёт манифест.
 * 2. convert_files_to_avif.task запускается только после успешного завершения поиска.
 *
 * Зависимости:
 * - find_files.task не зависит от результатов других тасков;
 * - convert_files_to_avif.task получает путь к списку через found-files.manifest_path;
 * - обе таски загружаются из соседней с этим job-файлом директории tasks/;
 * - для конвертации в PATH пользователя worker должна быть доступна команда avifenc;
 * - при недоступном каталоге, ошибке конвертации или превышении тайм-аута таск выбрасывает исключение,
 *   worker переводит find_files.job в blocked и не запускает следующие таски.
 */
return job(__FILE__, [
    task(
        name: 'find_files.task',
        id: 'found-files',
        input: [
            // Укажите корневой каталог для рекурсивного поиска.
            'path' => dirname(__DIR__),
            // Допустимы оба варианта: "jpg" и ".jpg".
            'extension' => 'jpg',
        ],
    ),
    task(
        name: 'convert_files_to_avif.task',
        id: 'converted-files',
        input: [
            // Большой список передаётся через файл, чтобы не хранить его целиком в Redis.
            'files' => result('found-files.manifest_path'),
            // Ограничение применяется отдельно к конвертации каждого файла.
            'timeout_seconds' => 240,
            // Можно заменить на абсолютный путь: ['/usr/bin/avifenc'].
            'avifenc_command' => ['avifenc'],
        ],
    ),
]);
