<?php

declare(strict_types=1);

namespace Pipeliner\Definition;

use InvalidArgumentException;

final readonly class TaskDefinition
{
    /**
     * Создаёт декларативное описание одного шага конвейера.
     *
     * @param array<string, mixed> $input
     */
    public function __construct(
        public string $name,
        public string $id,
        public array $input = [],
    ) {
        // Разрешает имя из латинских букв, цифр, _ и -, начинающееся с буквы и оканчивающееся на .task.
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\.task$/', $name)) {
            throw new InvalidArgumentException("Task name must end with .task: {$name}");
        }
        self::assertIdentifier($id, 'task id');
    }

    /** Проверяет безопасный идентификатор шага без точек, пробелов и разделителей пути. */
    private static function assertIdentifier(string $value, string $label): void
    {
        // Разрешает начинающийся с буквы идентификатор из латинских букв, цифр, _ и -.
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $value)) {
            throw new InvalidArgumentException("Invalid {$label}: {$value}");
        }
    }
}
