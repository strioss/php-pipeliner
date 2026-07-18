<?php

declare(strict_types=1);

namespace Pipeliner\Definition;

use InvalidArgumentException;

final readonly class OutputReference
{
    /** Создаёт ссылку на результат предыдущего шага, например page.path. */
    public function __construct(public string $path)
    {
        // Разрешает начинающийся с буквы id шага и необязательные сегменты через точку; запрещает пути и спецсимволы.
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*(?:\.[a-zA-Z0-9_-]+)*$/', $path)) {
            throw new InvalidArgumentException("Invalid result reference: {$path}");
        }
    }
}
