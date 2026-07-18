<?php

declare(strict_types=1);

use function Pipeliner\job;
use function Pipeliner\task;

require_once dirname(__DIR__, 3) . '/bootstrap.php';

return job(__FILE__, [
    task('analyze-file.task', [
        'file' => dirname(__DIR__, 3) . '/README.md',
    ]),
]);
