<?php
declare(strict_types=1);

// Backs up the application's database to storage/backups (gzipped SQL, newest 14 kept). Command line only (cron).
// Usage: php bin/backup.php [number-to-keep]
require __DIR__ . '/_boot.php';

use AryaHub\Core\Config;
use AryaHub\Database\Backup;
use AryaHub\Database\Database;

try {
    $config = Config::load($root, $configFile);
    $r = (new Backup(new Database($config->db())))->run($config->storagePath() . '/backups', max(1, (int) ($argv[1] ?? 14)));
    echo 'backup: ' . basename($r['file']) . " ({$r['tables']} tables, {$r['rows']} rows, {$r['bytes']} bytes), removed {$r['removed']} old\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
