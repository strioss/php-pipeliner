#!/usr/bin/env php
<?php

declare(strict_types=1);

use function Pipeliner\job;
use function Pipeliner\result;
use function Pipeliner\task;

require_once dirname(__DIR__) . '/bootstrap.php';

return job(__FILE__, [
    task(
        name: 'getsite.task',
        id: 'page',
        input: [
            'url' => 'https://example.com/',
            'timeout' => 60,
        ],
    ),
    task(
        name: 'analyze-file.task',
        input: [
            'file' => result('page.path'),
        ],
    ),
]);
