<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use Pipeliner\Definition\DefinitionCodec;
use Pipeliner\Definition\JobDefinition;
use Pipeliner\Definition\OutputReference;
use Pipeliner\Definition\TaskDefinition;
use Pipeliner\Redis\Keyspace;
use Pipeliner\Redis\RespClient;
use Pipeliner\Task\TaskContext;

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

$test('find files job declares search and AVIF conversion tasks',
/** Проверяет параметры поиска и передачу его манифеста AVIF-конвертеру. */
static function (): void {
    $job = require dirname(__DIR__) . '/jobs/find_files.job.php';
    assert($job instanceof JobDefinition);
    assert($job->name === 'find_files.job');
    assert(count($job->tasks) === 2);
    assert($job->tasks[0]->name === 'find_files.task');
    assert($job->tasks[0]->id === 'found-files');
    assert($job->tasks[0]->input['path'] === dirname(__DIR__));
    assert($job->tasks[0]->input['extension'] === 'jpg');
    assert($job->tasks[1]->name === 'convert_files_to_avif.task');
    assert($job->tasks[1]->id === 'converted-files');
    assert($job->tasks[1]->input['files'] instanceof OutputReference);
    assert($job->tasks[1]->input['files']->path === 'found-files.manifest_path');
    assert($job->tasks[1]->input['timeout_seconds'] === 240);
    assert($job->tasks[1]->input['avifenc_command'] === ['avifenc']);
});

$test('find files task recursively writes a sorted manifest',
/** Выполняет таск на временном дереве и проверяет созданный JSON-манифест. */
static function (): void {
    $temporaryRoot = sys_get_temp_dir() . '/php-pipeliner-find-files-' . bin2hex(random_bytes(8));
    $scanRoot = $temporaryRoot . '/scan';
    $nestedDirectory = $scanRoot . '/nested';
    $workDirectory = $temporaryRoot . '/work';
    assert(mkdir($nestedDirectory, 0770, true));
    assert(mkdir($workDirectory, 0770, true));

    $upperCaseFile = $scanRoot . '/alpha.PHP';
    $nestedFile = $nestedDirectory . '/beta.php';
    $ignoredFile = $nestedDirectory . '/ignored.txt';
    assert(file_put_contents($upperCaseFile, '<?php') !== false);
    assert(file_put_contents($nestedFile, '<?php') !== false);
    assert(file_put_contents($ignoredFile, 'ignored') !== false);

    $sockets = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    assert($sockets !== false);
    $redis = new RespClient([
        'connect_timeout' => 1.0,
        'read_timeout' => 1.0,
    ]);
    $socketProperty = new ReflectionProperty($redis, 'socket');
    $socketProperty->setValue($redis, $sockets[0]);

    // Ответы для cancellation check, progress 5%, cancellation check, progress 80% и progress 100%.
    $responses = "$-1\r\n:1\r\n$3\r\n1-0\r\n"
        . "$-1\r\n:1\r\n$3\r\n1-1\r\n"
        . ":1\r\n$3\r\n1-2\r\n";
    assert(fwrite($sockets[1], $responses) === strlen($responses));

    $manifestPath = $workDirectory . '/found-files.json';
    try {
        $task = require dirname(__DIR__) . '/jobs/tasks/find_files.task.php';
        $result = $task(
            new TaskContext($redis, new Keyspace('find-files-test'), 'test-run', 'test-task-run', $workDirectory),
            ['path' => $scanRoot, 'extension' => '.php'],
        );
        assert($result['manifest_path'] === $manifestPath);
        assert($result['file_count'] === 2);
        assert(is_file($manifestPath));

        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $expectedFiles = [realpath($upperCaseFile), realpath($nestedFile)];
        sort($expectedFiles, SORT_STRING);
        assert($manifest['root_path'] === realpath($scanRoot));
        assert($manifest['extension'] === 'php');
        assert($manifest['file_count'] === 2);
        assert($manifest['files'] === $expectedFiles);
    } finally {
        $redis->close();
        if (is_resource($sockets[1])) { fclose($sockets[1]); }
        foreach ([$manifestPath, $upperCaseFile, $nestedFile, $ignoredFile] as $path) {
            if (is_file($path)) { unlink($path); }
        }
        foreach ([$nestedDirectory, $scanRoot, $workDirectory, $temporaryRoot] as $directory) {
            if (is_dir($directory)) { rmdir($directory); }
        }
    }
});

$test('convert files to avif task converts manifest files',
/** Проверяет точный вызов avifenc, публикацию результата и результирующий манифест. */
static function (): void {
    $temporaryRoot = sys_get_temp_dir() . '/php-pipeliner-avif-' . bin2hex(random_bytes(8));
    $sourceDirectory = $temporaryRoot . '/source';
    $workDirectory = $temporaryRoot . '/work';
    $externalJobDirectory = $temporaryRoot . '/external-job';
    $externalTasksDirectory = $externalJobDirectory . '/tasks';
    assert(mkdir($sourceDirectory, 0770, true));
    assert(mkdir($workDirectory, 0770, true));
    assert(mkdir($externalTasksDirectory, 0770, true));

    $externalTaskPath = $externalTasksDirectory . '/convert_files_to_avif.task.php';
    assert(copy(dirname(__DIR__) . '/jobs/tasks/convert_files_to_avif.task.php', $externalTaskPath));

    $sourcePath = $sourceDirectory . '/sample.jpg';
    assert(file_put_contents($sourcePath, 'fake source image') !== false);

    $sourceManifestPath = $temporaryRoot . '/found-files.json';
    assert(file_put_contents($sourceManifestPath, json_encode([
        'files' => [$sourcePath],
    ], JSON_THROW_ON_ERROR)) !== false);

    $redisClients = [];
    $peerSockets = [];
    /** Создаёт TaskContext с ответами для двух cancellation check и четырёх обновлений прогресса. */
    $createContext = static function (string $prefix) use (&$redisClients, &$peerSockets, $workDirectory): TaskContext {
        $sockets = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        assert($sockets !== false);
        $redis = new RespClient([
            'connect_timeout' => 1.0,
            'read_timeout' => 1.0,
        ]);
        $socketProperty = new ReflectionProperty($redis, 'socket');
        $socketProperty->setValue($redis, $sockets[0]);
        $responses = "$-1\r\n:1\r\n$3\r\n2-0\r\n"
            . "$-1\r\n:1\r\n$3\r\n2-1\r\n"
            . ":1\r\n$3\r\n2-2\r\n"
            . ":1\r\n$3\r\n2-3\r\n";
        assert(fwrite($sockets[1], $responses) === strlen($responses));
        $redisClients[] = $redis;
        $peerSockets[] = $sockets[1];

        return new TaskContext($redis, new Keyspace($prefix), 'test-run', 'test-task-run', $workDirectory);
    };

    $outputPath = $sourcePath . '.avif';
    $resultManifestPath = $workDirectory . '/converted-files.json';
    $fakeAvifencPath = __DIR__ . '/fixtures/fake-avifenc.php';
    $avifencOptions = [
        '--min', '30',
        '--max', '45',
        '--speed', '3',
        '--jobs', '4',
        '--yuv', '420',
        '-d', '8',
        '--codec', 'aom',
    ];
    try {
        // Загружается копия из соседней с внешней джобой tasks/, а не файл из корня Pipeliner.
        $task = require $externalTaskPath;
        $result = $task(
            $createContext('avif-test-first'),
            [
                'files' => $sourceManifestPath,
                'timeout_seconds' => 240,
                'avifenc_command' => [PHP_BINARY, $fakeAvifencPath],
            ],
        );
        assert($result['manifest_path'] === $resultManifestPath);
        assert($result['source_count'] === 1);
        assert($result['converted_count'] === 1);
        assert($result['skipped_existing_count'] === 0);
        assert($result['timeout_seconds'] === 240);
        assert($result['encoder_options'] === $avifencOptions);
        assert(is_file($outputPath));
        $encoderPayload = json_decode((string) file_get_contents($outputPath), true, 512, JSON_THROW_ON_ERROR);
        assert($encoderPayload['options'] === $avifencOptions);
        assert($encoderPayload['source_path'] === realpath($sourcePath));
        assert($encoderPayload['source_sha256'] === hash_file('sha256', $sourcePath));

        $manifest = json_decode((string) file_get_contents($resultManifestPath), true, 512, JSON_THROW_ON_ERROR);
        assert($manifest['converted_count'] === 1);
        assert($manifest['skipped_existing_count'] === 0);
        assert($manifest['files'][0]['status'] === 'converted');
        assert($manifest['files'][0]['source_path'] === realpath($sourcePath));
        assert($manifest['files'][0]['output_path'] === realpath($outputPath));
        assert($manifest['files'][0]['output_bytes'] === filesize($outputPath));

        $existingHash = hash_file('sha256', $outputPath);
        assert($existingHash !== false);
        $secondResult = $task(
            $createContext('avif-test-second'),
            [
                'files' => [$sourcePath],
                'timeout_seconds' => 240,
                'avifenc_command' => [PHP_BINARY, $fakeAvifencPath],
            ],
        );
        assert($secondResult['converted_count'] === 0);
        assert($secondResult['skipped_existing_count'] === 1);
        assert(hash_file('sha256', $outputPath) === $existingHash);

        $secondManifest = json_decode(
            (string) file_get_contents($resultManifestPath),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        assert($secondManifest['files'][0]['status'] === 'skipped_existing');
        assert($secondManifest['files'][0]['output_path'] === realpath($outputPath));
    } finally {
        foreach ($redisClients as $redis) { $redis->close(); }
        foreach ($peerSockets as $socket) {
            if (is_resource($socket)) { fclose($socket); }
        }
        foreach ([$resultManifestPath, $sourceManifestPath, $outputPath, $sourcePath, $externalTaskPath] as $path) {
            if (is_file($path)) { unlink($path); }
        }
        foreach ([$sourceDirectory, $workDirectory, $externalTasksDirectory, $externalJobDirectory, $temporaryRoot] as $directory) {
            if (is_dir($directory)) { rmdir($directory); }
        }
    }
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
