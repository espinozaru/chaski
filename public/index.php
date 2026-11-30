<?php
declare(strict_types=1);

// CHASKI · the only public entry point.
// Recommended: keep chaski-app/ OUTSIDE the public folder (next to it). If your hosting does not allow that,
// put chaski-app/ inside this folder: the .htaccess here blocks it on Apache (check /admin/ → Connection for a warning).

// Local testing with PHP's built-in server (php -S): serve real static files (assets), never .php or hidden files.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $file = is_string($path) ? realpath(__DIR__ . rawurldecode($path)) : false;
    if ($file !== false && is_file($file) && str_starts_with($file, __DIR__ . DIRECTORY_SEPARATOR)
        && !preg_match('~(^|/)\.|\.(php\d?|phtml|phar)$~i', substr($file, strlen(__DIR__)))) {
        return false;
    }
}

$app = is_dir(dirname(__DIR__) . '/chaski-app') ? dirname(__DIR__) . '/chaski-app' : __DIR__ . '/chaski-app';
define('CHASKI_APP', $app);
require CHASKI_APP . '/chaski.php';
chaski_peticion();
