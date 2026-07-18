#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use function Pipeliner\pipeliner;

$command = $argv[1] ?? 'help';

try {
    switch ($command) {
        case 'worker':
            pipeliner()->worker()->run(in_array('--once', $argv, true));
            break;
        case 'status':
            $name = $argv[2] ?? throw new InvalidArgumentException('Usage: status <job>');
            echo json_encode(pipeliner()->monitor()->job($name)->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
            break;
        case 'run-status':
            $id = $argv[2] ?? throw new InvalidArgumentException('Usage: run-status <run-id>');
            echo json_encode(pipeliner()->monitor()->run($id)->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
            break;
        case 'cancel':
            $name = $argv[2] ?? throw new InvalidArgumentException('Usage: cancel <job> [reason]');
            $result = pipeliner()->cancellation()->cancelJob($name, implode(' ', array_slice($argv, 3)));
            echo json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
            break;
        case 'cancel-run':
            $id = $argv[2] ?? throw new InvalidArgumentException('Usage: cancel-run <run-id> [reason]');
            $result = pipeliner()->cancellation()->cancelRun($id, implode(' ', array_slice($argv, 3)));
            echo json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
            break;
        case 'blocked:retry':
            $id = $argv[2] ?? throw new InvalidArgumentException('Usage: blocked:retry <run-id>');
            pipeliner()->recovery()->retry($id);
            echo "Run {$id} queued for a full retry." . PHP_EOL;
            break;
        case 'blocked:skip':
            $id = $argv[2] ?? throw new InvalidArgumentException('Usage: blocked:skip <run-id>');
            pipeliner()->recovery()->skip($id);
            echo "Run {$id} skipped; the job reservation was advanced." . PHP_EOL;
            break;
        case 'help':
            echo <<<'HELP'
php-pipeliner

  php bin/pipeliner.php worker [--once]
  php bin/pipeliner.php status <job>
  php bin/pipeliner.php run-status <run-id>
  php bin/pipeliner.php cancel <job> [reason]
  php bin/pipeliner.php cancel-run <run-id> [reason]
  php bin/pipeliner.php blocked:retry <run-id>
  php bin/pipeliner.php blocked:skip <run-id>

Run a job directly through its executable file:
  ./jobs/getsite.job.php
HELP;
            echo PHP_EOL;
            break;
        default:
            throw new InvalidArgumentException("Unknown command: {$command}");
    }
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
