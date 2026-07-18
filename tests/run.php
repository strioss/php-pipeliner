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
