<?php
declare(strict_types=1);

// Front controller. The project root (app/, config/, storage/ ...) should live ABOVE public_html.
// If public/ was uploaded somewhere else, create public/root.php containing:  <?php return '/home/USER/aryahub';
$root = is_file(__DIR__ . '/root.php') ? (string) require __DIR__ . '/root.php' : dirname(__DIR__);
require $root . '/app/autoload.php';
AryaHub\App::run($root);
