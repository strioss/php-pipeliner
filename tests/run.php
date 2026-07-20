<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Pipeliner\Definition\DefinitionCodec;
use Pipeliner\Definition\JobDefinition;
use Pipeliner\Definition\OutputReference;
use Pipeliner\Definition\TaskDefinition;

$tests = [];

/** Регистрирует тестовый сценарий во встроенном минимальном test runner. */
$test = static function (string $name, callable $callback) use (&$tests): void {
    $tests[$name] = $callback;
};

$test('definition codec preserves tasks and result references',
/** Проверяет сериализацию определения джобы и ссылок на результаты. */
static function (): void {
    $codec = new DefinitionCodec();
    $job = new JobDefinition('sample.job', __FILE__, [
        new TaskDefinition('first.task', 'first', ['value' => 42]),
        new TaskDefinition('second.task', 'second', ['input' => new OutputReference('first.path')]),
    ], dirname(__DIR__) . '/jobs/tasks');
    $decoded = $codec->decode($codec->encode($job));
    assert($decoded->name === 'sample.job');
    assert(count($decoded->tasks) === 2);
    assert($decoded->tasks[1]->input['input'] instanceof OutputReference);
    assert($decoded->tasks[1]->input['input']->path === 'first.path');
    assert($decoded->tasksDirectory === realpath(dirname(__DIR__) . '/jobs/tasks'));
});

$test('job file can be loaded without dispatching',
/** Проверяет, что подключение job-файла возвращает описание и не запускает его. */
static function (): void {
    $job = require dirname(__DIR__) . '/jobs/getsite.job.php';
    assert($job instanceof JobDefinition);
    assert($job->name === 'getsite.job');
});

$test('update cache job declares sitemap touch, download and word count tasks',
/** Проверяет имя джобы, последовательность тасков и передачу результатов между тремя шагами. */
static function (): void {
    $job = require dirname(__DIR__) . '/jobs/update_cache_all.job.php';
    assert($job instanceof JobDefinition);
    assert($job->name === 'update_cache_all.job');
    assert(count($job->tasks) === 3);
    assert($job->tasks[0]->name === 'touch_sitemap.task');
    assert($job->tasks[0]->id === 'touch-sitemap');
    assert($job->tasks[0]->input['url'] === 'https://example.com/sitemap.xml');
    assert($job->tasks[0]->input['timeout'] === 60);
    assert($job->tasks[0]->input['accept_encoding'] === 'gzip');
    assert($job->tasks[1]->name === 'get_sitemap.task');
    assert($job->tasks[1]->id === 'sitemap-file');
    assert($job->tasks[1]->input['url'] instanceof OutputReference);
    assert($job->tasks[1]->input['url']->path === 'touch-sitemap.url');
    assert($job->tasks[1]->input['accept_encoding'] === 'gzip');
    assert($job->tasks[2]->name === 'count_words.task');
    assert($job->tasks[2]->id === 'word-count-file');
    assert($job->tasks[2]->input['file'] instanceof OutputReference);
    assert($job->tasks[2]->input['file']->path === 'sitemap-file.path');
    assert($job->tasks[2]->input['output_filename'] === 'sitemap-word-count.json');
});

$failures = 0;
foreach ($tests as $name => $callback) {
    try {
        $callback();
        echo "PASS {$name}" . PHP_EOL;
    } catch (Throwable $error) {
        $failures++;
        fwrite(STDERR, "FAIL {$name}: {$error->getMessage()}" . PHP_EOL);
    }
}

exit($failures === 0 ? 0 : 1);
