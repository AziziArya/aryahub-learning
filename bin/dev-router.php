<?php
// Local development only:  php -S 127.0.0.1:8000 -t public bin/dev-router.php
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . '/../public' . $path)) { return false; }   // static assets
require __DIR__ . '/../public/index.php';
