<?php

declare(strict_types=1);

namespace Pipeliner\Definition;

use InvalidArgumentException;

final readonly class OutputReference
{
    public function __construct(public string $path)
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*(?:\.[a-zA-Z0-9_-]+)*$/', $path)) {
            throw new InvalidArgumentException("Invalid result reference: {$path}");
        }
    }
}
