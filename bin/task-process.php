<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use function Pipeliner\pipeliner;

try {
    $runId = $argv[1] ?? throw new InvalidArgumentException('Missing run id.');
    $index = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
    if ($index === false || $index < 0) {
        throw new InvalidArgumentException('Invalid task index.');
    }
    pipeliner()->taskExecutor()->execute($runId, $index);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
