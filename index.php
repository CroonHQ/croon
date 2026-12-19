<?php

declare(strict_types=1);

/**
 * Croon front controller.
 *
 * Kept compatible with old PHP versions on purpose, so an unsupported server
 * shows a clear message instead of a parse error.
 */
// @phpstan-ignore smaller.alwaysFalse (this guard targets servers below the platform version)
if (PHP_VERSION_ID < 80300) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Croon requires PHP 8.3 or later. This server runs PHP ' . PHP_VERSION . '.';
    exit;
}

// Whatever PHP has to say goes to the server's log, never into an answer:
// a warning would show paths of the server and break the JSON around it.
// A host that disables `ini_set` keeps its own setting.
if (function_exists('ini_set')) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

require __DIR__ . '/vendor/autoload.php';

$app = new Croon\Application(__DIR__);
$request = Symfony\Component\HttpFoundation\Request::createFromGlobals();
$app->handle($request)->send();
$app->terminate($request);
