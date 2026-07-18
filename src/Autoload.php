<?php

declare(strict_types=1);

namespace Pipeliner;

final class Autoload
{
    public static function register(string $sourceDirectory): void
    {
        spl_autoload_register(static function (string $class) use ($sourceDirectory): void {
            $prefix = __NAMESPACE__ . '\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $relative = substr($class, strlen($prefix));
            $path = $sourceDirectory . '/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
        });
    }
}
