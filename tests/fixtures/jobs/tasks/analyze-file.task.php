<?php

declare(strict_types=1);

// Тестовый адаптер возвращает атомарный таск из основного примера проекта.
return require dirname(__DIR__, 4) . '/jobs/tasks/analyze-file.task.php';
