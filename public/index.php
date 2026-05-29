<?php
declare(strict_types=1);

// When invoked as the router script under PHP's built-in dev server
// (`php -S host:port public/index.php`), serve static files from public/
// directly. Apache + .htaccess does this naturally in production; the
// built-in server does not, and it 404s any URL with a dot in a path
// segment before falling through.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
    if ($path !== '/' && $path !== '/index.php' && is_file(__DIR__ . $path)) {
        return false;
    }
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';

$router = new App\Router();
require APP_ROOT . '/app/routes.php';
$router->dispatch($_SERVER['REQUEST_METHOD'], parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
