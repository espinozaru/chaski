<?php
declare(strict_types=1);

// CHASKI · the only public entry point.
// Recommended: keep chaski-app/ OUTSIDE the public folder (next to it). If your hosting does not allow that,
// put chaski-app/ inside this folder: the .htaccess here blocks it on Apache (check /admin/ → Connection for a warning).
$app = is_dir(dirname(__DIR__) . '/chaski-app') ? dirname(__DIR__) . '/chaski-app' : __DIR__ . '/chaski-app';
define('CHASKI_APP', $app);
require CHASKI_APP . '/chaski.php';
chaski_peticion();
