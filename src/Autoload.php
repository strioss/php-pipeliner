<?php

declare(strict_types=1);

namespace Pipeliner;

final class Autoload
{
    /** Регистрирует автозагрузку классов пространства имён Pipeliner из указанной директории. */
    public static function register(string $sourceDirectory): void
    {
        // Замыкание преобразует полное имя класса Pipeliner в путь соответствующего PHP-файла.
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
