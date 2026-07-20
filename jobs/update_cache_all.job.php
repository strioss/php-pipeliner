#!/usr/bin/env php
<?php

declare(strict_types=1);

use function Pipeliner\job;
use function Pipeliner\result;
use function Pipeliner\task;

require_once dirname(__DIR__) . '/bootstrap.php';

/**
 * Таски джобы:
 * 1. touch_sitemap.task
 * 2. get_sitemap.task
 * 3. count_words.task
 *
 * Назначение:
 * - touch_sitemap.task выполняет GET-запрос sitemap URL и требует итоговый HTTP 200.
 * - get_sitemap.task запрашивает gzip, потоково распаковывает sitemap во временную директорию
 *   запуска и возвращает путь к обычному файлу.
 * - count_words.task принимает скачанный файл, считает слова и записывает результат в новый JSON-файл.
 *
 * Порядок выполнения:
 * 1. touch_sitemap.task запускается первой.
 * 2. get_sitemap.task запускается только после успешного завершения touch_sitemap.task.
 * 3. count_words.task запускается только после успешного скачивания sitemap.
 *
 * Зависимости:
 * - touch_sitemap.task не зависит от результатов других тасков;
 * - get_sitemap.task получает URL через результат touch-sitemap.url;
 * - count_words.task получает скачанный файл через результат sitemap-file.path;
 * - успешный путь к JSON с числом слов доступен будущим шагам через word-count-file.path;
 * - при HTTP/сетевой ошибке или ошибке записи текущий таск завершается исключением,
 *   worker переводит update_cache_all.job в blocked и не запускает следующие таски.
 */
return job(__FILE__, [
    task(
        name: 'touch_sitemap.task',
        id: 'touch-sitemap',
        input: [
            // Замените пример адресом sitemap, который должен обновить или проверить кэш.
            'url' => 'https://example.com/sitemap.xml',
            'timeout' => 60,
            'max_redirects' => 5,
            'accept_encoding' => 'gzip',
        ],
    ),
    task(
        name: 'get_sitemap.task',
        id: 'sitemap-file',
        input: [
            'url' => result('touch-sitemap.url'),
            'timeout' => 60,
            'max_redirects' => 5,
            'accept_encoding' => 'gzip',
            'max_bytes' => 104857600,
        ],
    ),
    task(
        name: 'count_words.task',
        id: 'word-count-file',
        input: [
            'file' => result('sitemap-file.path'),
            'output_filename' => 'sitemap-word-count.json',
            'max_input_bytes' => 104857600,
        ],
    ),
]);
