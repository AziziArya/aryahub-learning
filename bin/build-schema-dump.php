<?php
// Regenerates database/dist/aryahub-schema.sql (import via phpMyAdmin). Needs no database connection.
declare(strict_types=1);
require __DIR__ . '/_boot.php';

use AryaHub\Database\Database;
use AryaHub\Database\Migrator;

$m = new Migrator(new Database(['host' => '', 'name' => '', 'user' => '', 'pass' => '']), $root . '/database/migrations');   // lazy: never connects
$out = $root . '/database/dist/aryahub-schema.sql';
file_put_contents($out, $m->dump());
echo "Wrote $out (" . filesize($out) . " bytes)\n";
