<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Pipeliner\Application;
use Pipeliner\Definition\JobDefinition;
use Pipeliner\Definition\TaskDefinition;
use Pipeliner\Exception\JobAlreadyActiveException;

$config = require dirname(__DIR__) . '/config/pipeliner.php';
$app = Application::fromConfig($config);

$externalJobFile = __DIR__ . '/fixtures/jobs/selftest.job.php';
$first = $app->dispatcher()->dispatchFile($externalJobFile);
assert($app->monitor()->job('selftest.job')->activeRunId === $first);

$duplicateRejected = false;
try {
    $app->dispatcher()->dispatchFile($externalJobFile);
} catch (JobAlreadyActiveException $error) {
    $duplicateRejected = $error->activeRunId === $first;
}
assert($duplicateRejected);

$second = $app->dispatcher()->enqueueFileAfterCurrent($externalJobFile);
assert($app->monitor()->job('selftest.job')->waitingRuns === 1);

$app->worker()->run(true);
$afterFirst = $app->monitor()->job('selftest.job');
assert($afterFirst->activeRunId === $second);
assert($afterFirst->waitingRuns === 0);

$app->worker()->run(true);
$complete = $app->monitor()->job('selftest.job');
assert($complete->state === 'free');
assert($app->monitor()->run($first)->effectiveStatus === 'completed');
assert($app->monitor()->run($second)->effectiveStatus === 'completed');

echo "PASS Redis dispatch, duplicate protection, explicit queue and sequential worker" . PHP_EOL;

$badJob = new JobDefinition('failing.job', __FILE__, [
    new TaskDefinition('analyze-file.task', 'analyze-file', [
        'file' => dirname(__DIR__) . '/var/definitely-missing.file',
    ]),
], dirname(__DIR__) . '/jobs/tasks');
$badRun = $app->dispatcher()->dispatchDefinition($badJob);
$app->worker()->run(true);
assert($app->monitor()->job('failing.job')->state === 'blocked');

$app->recovery()->retry($badRun);
assert($app->monitor()->run($badRun)->effectiveStatus === 'queued');
$app->worker()->run(true);
assert($app->monitor()->job('failing.job')->state === 'blocked');

$app->recovery()->skip($badRun);
assert($app->monitor()->job('failing.job')->state === 'free');
assert($app->monitor()->run($badRun)->effectiveStatus === 'failed');

echo "PASS blocked run requires explicit retry or skip" . PHP_EOL;
