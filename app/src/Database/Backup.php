<?php
declare(strict_types=1);

namespace AryaHub\Database;

use AryaHub\Core\Clock;
use AryaHub\Core\Config;

/**
 * A gzipped SQL dump of the application's own database, written with mysqli only (shared hosting may not allow mysqldump).
 * Restore: import the .sql.gz file into an EMPTY database (phpMyAdmin > Import). Each statement ends with a "-- @@" line.
 */
final class Backup
{
    public const PREFIX = 'aryahub-';
    private const ROWS_PER_INSERT = 100;
    private const NAME = '/^aryahub-\d{8}-\d{6}\.sql\.gz$/';

    public function __construct(private readonly Database $db) {}

    /** @return array{file: string, tables: int, rows: int, bytes: int, removed: int} */
    public function run(string $dir, int $keep = 14): array
    {
        $name = (string) $this->db->value('SELECT DATABASE()');
        if ($name === '' || in_array(strtolower($name), Config::FORBIDDEN_DATABASES, true)) { throw new \RuntimeException('Refusing to back up this database.'); }
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) { throw new \RuntimeException("Cannot create $dir."); }
        if (!is_file("$dir/.htaccess")) {   // a second line of defence if storage ever ends up inside the web root
            file_put_contents("$dir/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        }
        $file = $dir . '/' . self::PREFIX . Clock::now()->format('Ymd-His') . '.sql.gz';
        $part = $file . '.part';
        $gz = gzopen($part, 'wb6');
        if ($gz === false) { throw new \RuntimeException("Cannot write $part."); }
        @chmod($part, 0600);
        $put = static function (string $sql) use ($gz): void {
            if (gzwrite($gz, $sql) !== strlen($sql)) { throw new \RuntimeException('Writing the backup failed (disk full?).'); }
        };
        $tables = 0;
        $rows = 0;
        $done = false;
        try {
            $this->db->raw('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->db->raw('START TRANSACTION WITH CONSISTENT SNAPSHOT');   // one moment in time for all tables
            $put("-- AryaHub Learning backup, " . Clock::now()->format('c') . "\nSET NAMES utf8mb4;\n-- @@\nSET time_zone = '+00:00';\n-- @@\nSET FOREIGN_KEY_CHECKS = 0;\n-- @@\n");
            $list = $this->db->all("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name");
            foreach ($list as $r) {
                $table = str_replace('`', '``', (string) $r['t']);
                $create = (string) array_values($this->db->all("SHOW CREATE TABLE `$table`")[0])[1];
                $put("$create;\n-- @@\n");
                $tables++;
                $batch = [];
                // Literals are built after the stream pauses: escaping uses the same connection.
                $flush = function () use (&$batch, $put, $table): void {
                    if ($batch === []) { return; }
                    $values = array_map(fn(array $row): string => '(' . implode(',', array_map($this->db->literal(...), $row)) . ')', $batch);
                    $put("INSERT INTO `$table` VALUES\n" . implode(",\n", $values) . ";\n-- @@\n");
                    $batch = [];
                };
                foreach ($this->db->stream("SELECT * FROM `$table`") as $row) {
                    $batch[] = $row;
                    $rows++;
                    if (count($batch) >= self::ROWS_PER_INSERT) { $flush(); }
                }
                $flush();
            }
            foreach ($this->db->all('SELECT trigger_name AS t FROM information_schema.triggers WHERE trigger_schema = DATABASE() ORDER BY trigger_name') as $r) {
                $show = $this->db->all('SHOW CREATE TRIGGER `' . str_replace('`', '``', (string) $r['t']) . '`')[0];
                $sql = preg_replace('/^CREATE\s+DEFINER=\S+\s+/', 'CREATE ', (string) $show['SQL Original Statement']);
                $put("DELIMITER \$\$\n$sql\$\$\nDELIMITER ;\n-- @@\n");
            }
            $put("SET FOREIGN_KEY_CHECKS = 1;\n-- @@\n-- end of backup\n");
            $this->db->raw('COMMIT');
            $done = true;
        } finally {
            gzclose($gz);
            if (!$done) { @unlink($part); }
        }
        if (!rename($part, $file)) { throw new \RuntimeException("Cannot rename $part."); }
        $old = array_values(array_filter(scandir($dir) ?: [], static fn(string $n): bool => preg_match(self::NAME, $n) === 1));
        rsort($old);
        $removed = 0;
        foreach (array_slice($old, max(1, $keep)) as $n) { if (unlink("$dir/$n")) { $removed++; } }
        return ['file' => $file, 'tables' => $tables, 'rows' => $rows, 'bytes' => (int) filesize($file), 'removed' => $removed];
    }

    /** ISO time of the newest backup in $dir, or null. */
    public static function latest(string $dir): ?string
    {
        $all = is_dir($dir) ? array_values(array_filter(scandir($dir) ?: [], static fn(string $n): bool => preg_match(self::NAME, $n) === 1)) : [];
        rsort($all);
        return $all === [] ? null : gmdate('Y-m-d\TH:i:s\Z', (int) filemtime("$dir/{$all[0]}"));
    }
}
