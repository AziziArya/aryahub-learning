<?php
declare(strict_types=1);

// Shared bootstrap for CLI scripts (dev machines, cPanel cron). Refuses to run under a web server.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require $root . '/app/autoload.php';
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) { return false; }   // honour the @ operator
    throw new ErrorException($str, 0, $no, $file, $line);
});
$configFile = getenv('ARYAHUB_CONFIG') ?: null;
