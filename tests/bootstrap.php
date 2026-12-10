<?php

declare(strict_types=1);

// Register the native randomness probe before any strategy resolves its callable.
require_once __DIR__ . '/Fixture/DefaultRandomProbe.php';

$package = dirname(__DIR__);
if (is_file($package . '/vendor/autoload.php')) {
    $loader = require $package . '/vendor/autoload.php';
} else {
    require dirname($package) . '/cqrs/tests/bootstrap.php';
}
$loader->addPsr4('Componenta\\CQRS\\', dirname(__DIR__) . '/src', true);
$loader->addPsr4('Componenta\\CQRS\\Tests\\', __DIR__, true);
