<?php

declare(strict_types=1);

define('PIPELINER_ROOT', __DIR__);

require_once PIPELINER_ROOT . '/src/Autoload.php';

Pipeliner\Autoload::register(PIPELINER_ROOT . '/src');

require_once PIPELINER_ROOT . '/src/Pipeliner.php';
