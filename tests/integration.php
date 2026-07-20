<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Pipeliner\Application;
use Pipeliner\Definition\JobDefinition;
use Pipeliner\Definition\OutputReference;
use Pipeliner\Definition\TaskDefinition;
use Pipeliner\Exception\JobAlreadyActiveException;
use Pipeliner\Exception\PipelinerException;
use Pipeliner\Redis\Keyspace;

putenv('PIPELINER_CANCEL_POLL_MS=50');
putenv('PIPELINER_CANCEL_GRACE_SECONDS=0');
putenv('PIPELINER_CLEANUP_DELAY_HOURS=0');
putenv('PIPELINER_TASK_LOG_MAX_BYTES=65536');
putenv('PIPELINER_TASK_LOG_MAX_ARCHIVES=3');

$config = require dirname(__DIR__) . '/config/pipeliner.php';
$app = Application::fromConfig($config);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

/** Ждёт выполнения условия до тайм-аута, не блокируя проверяемый дочерний worker. */
$waitUntil = static function (callable $condition, float $timeoutSeconds = 10.0): bool {
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        if ($condition()) { return true; }
        usleep(50_000);
    } while (microtime(true) < $deadline);

    return false;
};

$beforeWorkerConfig = $config;
$beforeWorkerConfig['redis']['prefix'] .= ':before-worker';
$beforeWorkerApp = Application::fromConfig($beforeWorkerConfig);
$cancelledWithoutGroupRun = $beforeWorkerApp->dispatcher()->dispatchFile(__DIR__ . '/fixtures/jobs/cancellable.job.php');
$cancelledWithoutGroup = $beforeWorkerApp->cancellation()->cancelRun($cancelledWithoutGroupRun, 'worker not started');
assert($cancelledWithoutGroup->status === 'cancelled');
assert($beforeWorkerApp->monitor()->job('cancellable.job')->state === 'free');

echo "PASS queued run can be cancelled before the first worker starts" . PHP_EOL;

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

if (PHP_OS_FAMILY !== 'Windows') {
    $logChunks = 50; $logChunkBytes = 4096; $logMaxBytes = 65536; $logArchives = 3;
    $logRun = $app->dispatcher()->dispatchDefinition(new JobDefinition('log-rotation.job', __FILE__, [
        new TaskDefinition('log-output.task', 'log-output', ['chunks' => $logChunks, 'chunk_bytes' => $logChunkBytes]),
    ], __DIR__ . '/fixtures/jobs/tasks'));
    $app->worker()->run(true);
    assert($app->monitor()->run($logRun)->effectiveStatus === 'completed');
    $logDirectory = dirname(__DIR__) . '/var/runs/' . $logRun;

    /** Собирает архивы от самого старого к текущему файлу, восстанавливая исходный порядок байтов. */
    $readRotatedLog = static function (string $path, int $archives): string {
        $content = '';
        for ($archive = $archives; $archive >= 1; $archive--) {
            $archivePath = $path . '.' . $archive;
            if (is_file($archivePath)) { $content .= file_get_contents($archivePath); }
        }

        return $content . file_get_contents($path);
    };

    /** Строит ожидаемый поток тех же меняющихся символов, которые печатает тестовый таск. */
    $expectedLog = static function (int $asciiBase) use ($logChunks, $logChunkBytes): string {
        $content = '';
        for ($index = 0; $index < $logChunks; $index++) { $content .= str_repeat(chr($asciiBase + $index % 26), $logChunkBytes); }

        return $content;
    };

    foreach (['out' => 65, 'err' => 97] as $stream => $asciiBase) {
        $path = $logDirectory . "/task-0.{$stream}.log";
        assert($readRotatedLog($path, $logArchives) === $expectedLog($asciiBase));
        assert(!file_exists($path . '.' . ($logArchives + 1)));
        for ($archive = 0; $archive <= $logArchives; $archive++) {
            $candidate = $archive === 0 ? $path : $path . '.' . $archive;
            assert(is_file($candidate));
            assert(filesize($candidate) <= $logMaxBytes);
        }
    }

    echo "PASS stdout and stderr are rotated during large task output" . PHP_EOL;
}

$portProbe = stream_socket_server('tcp://127.0.0.1:0', $httpErrorNumber, $httpErrorMessage);
assert(is_resource($portProbe), "Cannot reserve local HTTP test port: {$httpErrorNumber} {$httpErrorMessage}");
$httpAddress = stream_socket_get_name($portProbe, false);
assert(is_string($httpAddress));
$httpPort = (int) substr((string) strrchr($httpAddress, ':'), 1);
fclose($portProbe);
$httpServer = null;
try {
    $httpServer = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$httpPort}", __DIR__ . '/fixtures/http-router.php'],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $httpServerPipes,
        __DIR__,
    );
    assert(is_resource($httpServer));

    /** Проверяет готовность тестового HTTP-сервера по TCP без отправки лишнего sitemap-запроса. */
    $httpReady = $waitUntil(static function () use ($httpPort): bool {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$httpPort}", $number, $message, 0.1);
        if (!is_resource($socket)) { return false; }
        fclose($socket);

        return true;
    });
    assert($httpReady);

    $touchTasksDirectory = dirname(__DIR__) . '/jobs/tasks';
    $touchSuccessRun = $app->dispatcher()->dispatchDefinition(new JobDefinition('touch-sitemap-success.job', __FILE__, [
        new TaskDefinition('touch_sitemap.task', 'touch-sitemap', [
            'url' => "http://127.0.0.1:{$httpPort}/redirect",
            'timeout' => 5,
            'max_redirects' => 3,
            'accept_encoding' => 'gzip',
        ]),
        new TaskDefinition('get_sitemap.task', 'sitemap-file', [
            'url' => new OutputReference('touch-sitemap.url'),
            'timeout' => 5,
            'max_redirects' => 3,
            'accept_encoding' => 'gzip',
            'max_bytes' => 1048576,
        ]),
        new TaskDefinition('count_words.task', 'word-count-file', [
            'file' => new OutputReference('sitemap-file.path'),
            'output_filename' => 'sitemap-word-count.json',
            'max_input_bytes' => 1048576,
        ]),
    ], $touchTasksDirectory));
    $app->worker()->run(true);
    assert($app->monitor()->run($touchSuccessRun)->effectiveStatus === 'completed');
    $touchKeys = new Keyspace((string) $config['redis']['prefix']);
    $touchResultJson = $app->redis()->command(['HGET', $touchKeys->results($touchSuccessRun), 'touch-sitemap']);
    $touchResult = json_decode((string) $touchResultJson, true, 512, JSON_THROW_ON_ERROR);
    assert($touchResult['status_code'] === 200);
    assert(str_contains((string) file_get_contents(dirname(__DIR__) . "/var/runs/{$touchSuccessRun}/task-0.out.log"), 'OK: HTTP 200'));
    $sitemapResultJson = $app->redis()->command(['HGET', $touchKeys->results($touchSuccessRun), 'sitemap-file']);
    $sitemapResult = json_decode((string) $sitemapResultJson, true, 512, JSON_THROW_ON_ERROR);
    assert($sitemapResult['status_code'] === 200);
    assert($sitemapResult['requested_encoding'] === 'gzip');
    assert($sitemapResult['content_encoding'] === 'gzip');
    assert($sitemapResult['bytes'] > 0);
    assert(is_file($sitemapResult['path']));
    assert(file_get_contents($sitemapResult['path']) === "<?xml version=\"1.0\"?><urlset/>");
    assert(str_contains((string) file_get_contents(dirname(__DIR__) . "/var/runs/{$touchSuccessRun}/task-1.out.log"), 'downloaded'));
    $wordCountResultJson = $app->redis()->command(['HGET', $touchKeys->results($touchSuccessRun), 'word-count-file']);
    $wordCountResult = json_decode((string) $wordCountResultJson, true, 512, JSON_THROW_ON_ERROR);
    assert($wordCountResult['word_count'] === 5);
    assert($wordCountResult['source_path'] === $sitemapResult['path']);
    assert($wordCountResult['filename'] === 'sitemap-word-count.json');
    assert(is_file($wordCountResult['path']));
    $wordCountFile = json_decode((string) file_get_contents($wordCountResult['path']), true, 512, JSON_THROW_ON_ERROR);
    assert($wordCountFile['word_count'] === 5);
    assert(str_contains((string) file_get_contents(dirname(__DIR__) . "/var/runs/{$touchSuccessRun}/task-2.out.log"), 'counted 5 words'));

    $touchFailureRun = $app->dispatcher()->dispatchDefinition(new JobDefinition('touch-sitemap-failure.job', __FILE__, [
        new TaskDefinition('touch_sitemap.task', 'touch-sitemap', [
            'url' => "http://127.0.0.1:{$httpPort}/error",
            'timeout' => 5,
        ]),
    ], $touchTasksDirectory));
    $app->worker()->run(true);
    $touchFailure = $app->monitor()->run($touchFailureRun);
    assert($touchFailure->effectiveStatus === 'blocked');
    assert(str_contains($touchFailure->data['error'] ?? '', 'expected HTTP 200, received HTTP 503'));
    $touchFailureLog = (string) file_get_contents(dirname(__DIR__) . "/var/runs/{$touchFailureRun}/task-0.err.log");
    assert(str_contains($touchFailureLog, 'touch_sitemap.task failed'));
    assert(str_contains($touchFailureLog, 'HTTP 503'));
    $app->recovery()->skip($touchFailureRun);

    $downloadFailureRun = $app->dispatcher()->dispatchDefinition(new JobDefinition('get-sitemap-failure.job', __FILE__, [
        new TaskDefinition('get_sitemap.task', 'sitemap-file', [
            'url' => "http://127.0.0.1:{$httpPort}/truncated",
            'timeout' => 5,
            'max_bytes' => 1048576,
        ]),
    ], $touchTasksDirectory));
    $app->worker()->run(true);
    $downloadFailure = $app->monitor()->run($downloadFailureRun);
    assert($downloadFailure->effectiveStatus === 'blocked');
    assert(str_contains($downloadFailure->data['error'] ?? '', 'get_sitemap.task'));
    assert(str_contains($downloadFailure->data['error'] ?? '', 'incomplete response'));
    $downloadFailureLog = (string) file_get_contents(dirname(__DIR__) . "/var/runs/{$downloadFailureRun}/task-0.err.log");
    assert(str_contains($downloadFailureLog, 'get_sitemap.task failed'));
    assert(str_contains($downloadFailureLog, 'incomplete response'));
    assert(glob(dirname(__DIR__) . "/var/runs/{$downloadFailureRun}/sitemap-*") === []);
    $app->recovery()->skip($downloadFailureRun);

    echo "PASS sitemap touch, download and word count pipeline handles success and failure" . PHP_EOL;
} finally {
    if (is_resource($httpServer)) {
        if (proc_get_status($httpServer)['running']) { proc_terminate($httpServer, 9); }
        proc_close($httpServer);
    }
}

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

$cancellableJobFile = __DIR__ . '/fixtures/jobs/cancellable.job.php';
$cancellableRun = $app->dispatcher()->dispatchFile($cancellableJobFile);
$workerProcess = null;
$workerPipes = [];
try {
    $workerProcess = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/bin/pipeliner.php', 'worker', '--once'],
        [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $workerPipes,
        dirname(__DIR__),
    );
    assert(is_resource($workerProcess));
    /** Проверяет, что worker уже начал именно долгий тестовый таск. */
    $running = $waitUntil(static function () use ($app, $cancellableRun): bool {
        $run = $app->monitor()->run($cancellableRun);

        return $run->effectiveStatus === 'running' && ($run->data['current_task'] ?? '') === 'wait.task';
    });
    assert($running);

    $cancellation = $app->cancellation()->cancelJob('cancellable.job', 'integration test');
    assert($cancellation->runId === $cancellableRun);
    assert($cancellation->status === 'cancelling');
    $workerExitCode = null;
    /** Проверяет, что worker подтвердил остановку дочернего процесса и завершился. */
    $workerStopped = $waitUntil(static function () use ($workerProcess, &$workerExitCode): bool {
        $status = proc_get_status($workerProcess);
        if ($status['running']) { return false; }
        $workerExitCode = (int) $status['exitcode'];

        return true;
    });
    assert($workerStopped);

    foreach ($workerPipes as $pipe) { fclose($pipe); }
    $closedExit = proc_close($workerProcess);
    $workerProcess = null;
    assert($workerExitCode === 0 || $closedExit === 0);
} finally {
    if (is_resource($workerProcess)) {
        if (proc_get_status($workerProcess)['running']) { proc_terminate($workerProcess, 9); }
        foreach ($workerPipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        proc_close($workerProcess);
    }
}

$cancelled = $app->monitor()->run($cancellableRun);
assert($cancelled->effectiveStatus === 'cancelled');
assert($cancelled->data['resolution'] === 'cancelled');
assert($cancelled->data['cancel_reason'] === 'integration test');
assert($app->monitor()->job('cancellable.job')->state === 'free');

$queuedAgain = $app->dispatcher()->dispatchFile($cancellableJobFile);
$waitingAfterCancellation = $app->dispatcher()->enqueueFileAfterCurrent($cancellableJobFile);
$cancelledBeforeStart = $app->cancellation()->cancelRun($queuedAgain, 'cancel before start');
assert($cancelledBeforeStart->status === 'cancelled');
assert($app->monitor()->run($queuedAgain)->effectiveStatus === 'cancelled');
$afterQueuedCancellation = $app->monitor()->job('cancellable.job');
assert($afterQueuedCancellation->activeRunId === $waitingAfterCancellation);
assert($afterQueuedCancellation->state === 'queued');
assert($afterQueuedCancellation->waitingRuns === 0);
$app->cancellation()->cancelRun($waitingAfterCancellation, 'clean up promoted run');
assert($app->monitor()->job('cancellable.job')->state === 'free');

echo "PASS running task is stopped, cancelled and can be dispatched again" . PHP_EOL;

$keys = new Keyspace((string) $config['redis']['prefix']);
$redis = $app->redis();
assert((int) $redis->command(['EXISTS', $keys->legacyHistory('selftest.job')]) === 0);
assert((int) $redis->command(['XLEN', $keys->ready()]) === 0);

$protectedRun = $app->dispatcher()->dispatchFile($cancellableJobFile);
$dryRun = $app->cleanup()->run(true, false, 0, 10, 100);
assert($dryRun->status === 'dry_run');
assert($dryRun->dueRuns >= 1);
assert($app->monitor()->run($protectedRun)->effectiveStatus === 'queued');
$app->cancellation()->cancelRun($protectedRun, 'cleanup test');

$redis->command(['ZREM', $keys->cleanup(), $queuedAgain]);
$redis->command(['ZADD', $keys->legacyHistory('cancellable.job'), (int) floor(microtime(true) * 1000), $queuedAgain]);
$redis->command(['XADD', $keys->ready(), '*', 'run_id', $queuedAgain, 'job', 'cancellable.job']);
$cleanup = $app->cleanup()->run(false, true, 0, 10, 100);
assert($cleanup->status === 'completed');
assert($cleanup->deletedRuns >= 1);
assert($cleanup->legacyIndexedRuns >= 1);
assert($cleanup->legacyHistoryKeys >= 1);
assert($cleanup->legacyQueueEntries >= 1);
assert($cleanup->runtimeDirectoriesDeleted >= 1);
assert($cleanup->runtimeDirectoriesFailed === 0);
assert($cleanup->runtimePending === 0);
assert((int) $redis->command(['EXISTS', $keys->legacyHistory('cancellable.job')]) === 0);
assert((int) $redis->command(['XLEN', $keys->ready()]) === 0);
assert(!is_dir(dirname(__DIR__) . '/var/runs/' . $cancellableRun));

$deletedRunRejected = false;
try {
    $app->monitor()->run($protectedRun);
} catch (PipelinerException) {
    $deletedRunRejected = true;
}
assert($deletedRunRejected);

$beforeWorkerCleanup = $beforeWorkerApp->cleanup()->run(false, false, 0, 10, 100);
assert($beforeWorkerCleanup->deletedRuns === 1);

$orphanRunId = str_repeat('a', 32);
$redis->command(['ZADD', $keys->runtimeCleanup(), (int) floor(microtime(true) * 1000), $orphanRunId]);
$unavailableRuntimeConfig = $config;
$unavailableRuntimeConfig['paths']['runtime'] = dirname(__DIR__) . '/var/definitely-missing-runtime-root';
$failedRuntimeCleanup = Application::fromConfig($unavailableRuntimeConfig)->cleanup()->run(false, false, 0, 10, 100);
assert($failedRuntimeCleanup->status === 'completed_with_errors');
assert($failedRuntimeCleanup->runtimeDirectoriesFailed === 1);
assert($failedRuntimeCleanup->runtimePending === 1);
assert($failedRuntimeCleanup->runtimeLastError !== '');

$orphanDirectory = dirname(__DIR__) . '/var/runs/' . $orphanRunId;
assert(mkdir($orphanDirectory . '/nested', 0770, true));
assert(file_put_contents($orphanDirectory . '/nested/temp.txt', 'temporary') !== false);
$sentinel = dirname(__DIR__) . '/var/runtime-cleanup-sentinel.txt';
assert(file_put_contents($sentinel, 'keep') !== false);
if (PHP_OS_FAMILY !== 'Windows') { assert(symlink($sentinel, $orphanDirectory . '/sentinel-link')); }
$orphanCleanup = $app->cleanup()->run(false, false, 0, 10, 100);
assert($orphanCleanup->runtimeDirectoriesDeleted === 1);
assert($orphanCleanup->runtimeDirectoriesFailed === 0);
assert($orphanCleanup->runtimePending === 0);
assert(!file_exists($orphanDirectory));
assert(file_get_contents($sentinel) === 'keep');
assert(unlink($sentinel));

echo "PASS cleanup removes terminal data without storing permanent history" . PHP_EOL;
