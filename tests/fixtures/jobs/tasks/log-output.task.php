<?php

declare(strict_types=1);

use Pipeliner\Task\TaskContext;

/** Тестовый таск создаёт большой чередующийся вывод одновременно в stdout и stderr. */
return static function (TaskContext $context, array $input): array {
    $chunks = max(1, (int) ($input['chunks'] ?? 50));
    $chunkBytes = max(1, (int) ($input['chunk_bytes'] ?? 4096));

    /** Полностью записывает тестовый блок даже при частичной записи в pipe. */
    $writeAll = static function ($stream, string $data): void {
        $length = strlen($data); $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) { throw new RuntimeException('Cannot write test task output.'); }
            $offset += $written;
        }
    };

    for ($index = 0; $index < $chunks; $index++) {
        $writeAll(STDOUT, str_repeat(chr(65 + $index % 26), $chunkBytes));
        $writeAll(STDERR, str_repeat(chr(97 + $index % 26), $chunkBytes));
    }

    return ['bytes_per_stream' => $chunks * $chunkBytes, 'directory' => $context->workDirectory()];
};
