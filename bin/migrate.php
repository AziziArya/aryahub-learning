<?php
// Usage: php bin/migrate.php          (config/config.php, or ARYAHUB_CONFIG=/path/to/config.php)
declare(strict_types=1);
require __DIR__ . '/_boot.php';

use AryaHub\Core\Config;
use AryaHub\Database\Database;
use AryaHub\Database\Migrator;

$config = Config::load($root, $configFile);
$m = new Migrator(new Database($config->db()), $config->migrationsPath());
$r = $m->run();
echo 'Applied ' . count($r['applied']) . ' migration(s)' . ($r['applied'] ? ': ' . implode(', ', $r['applied']) : '') . "; {$r['already']} already up to date.\n";
foreach ($r['features'] as $name => $f) { echo "feature $name: {$f['status']}" . ($f['detail'] ? " ({$f['detail']})" : '') . "\n"; }
