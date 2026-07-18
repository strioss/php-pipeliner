<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/** Тестовый долгий таск намеренно не опрашивает контекст, чтобы проверить принудительную остановку процесса worker'ом. */
return static function (TaskContext $context, array $input): array {
    sleep(max(1, (int) ($input['seconds'] ?? 30)));

    return ['finished' => true, 'directory' => $context->workDirectory()];
};
