<?php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/api.php' || $path === '/api') {
    require __DIR__ . '/api.php';
    exit;
}

require __DIR__ . '/run_local.php';
