#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use function Pipeliner\pipeliner;

$command = $argv[1] ?? 'help';

/** Возвращает целое значение CLI-опции вида --name=N либо null, если опция не передана. */
$integerOption = static function (array $arguments, string $name): ?int {
    $prefix = "--{$name}=";
    foreach ($arguments as $argument) {
        if (!str_starts_with($argument, $prefix)) { continue; }
        $value = substr($argument, strlen($prefix));
        if ($value === '' || !ctype_digit($value)) { throw new InvalidArgumentException("Option --{$name} must be a non-negative integer."); }

        return (int) $value;
    }

    return null;
};

try {
    switch ($command) {
        case 'ping':
            $reply = pipeliner()->redis()->command(['PING']);
            if ($reply !== 'PONG') { throw new RuntimeException('Redis PING did not return PONG.'); }
            echo "PONG" . PHP_EOL;
            break;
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
        case 'cleanup':
            $arguments = array_slice($argv, 2);
            foreach ($arguments as $argument) {
                if (in_array($argument, ['--dry-run', '--legacy'], true)) { continue; }
                if (str_starts_with($argument, '--delay-hours=') || str_starts_with($argument, '--batch=') || str_starts_with($argument, '--max-runs=')) { continue; }
                throw new InvalidArgumentException("Unknown cleanup option: {$argument}");
            }
            $report = pipeliner()->cleanup()->run(
                in_array('--dry-run', $arguments, true),
                in_array('--legacy', $arguments, true),
                $integerOption($arguments, 'delay-hours'),
                $integerOption($arguments, 'batch'),
                $integerOption($arguments, 'max-runs'),
            );
            echo json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
            if ($report->runtimeDirectoriesFailed > 0) { exit(1); }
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

  ./bin/pipeliner.php ping
  ./bin/pipeliner.php worker [--once]
  ./bin/pipeliner.php status <job>
  ./bin/pipeliner.php run-status <run-id>
  ./bin/pipeliner.php cancel <job> [reason]
  ./bin/pipeliner.php cancel-run <run-id> [reason]
  ./bin/pipeliner.php cleanup [--dry-run] [--legacy] [--delay-hours=N] [--batch=N] [--max-runs=N]
  ./bin/pipeliner.php blocked:retry <run-id>
  ./bin/pipeliner.php blocked:skip <run-id>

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
