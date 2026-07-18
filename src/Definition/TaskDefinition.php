<?php

declare(strict_types=1);

namespace Pipeliner\Definition;

use InvalidArgumentException;

final readonly class TaskDefinition
{
    /** @param array<string, mixed> $input */
    public function __construct(
        public string $name,
        public string $id,
        public array $input = [],
    ) {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\.task$/', $name)) {
            throw new InvalidArgumentException("Task name must end with .task: {$name}");
        }
        self::assertIdentifier($id, 'task id');
    }

    private static function assertIdentifier(string $value, string $label): void
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $value)) {
            throw new InvalidArgumentException("Invalid {$label}: {$value}");
        }
    }
}
