<?php
declare(strict_types=1);

namespace AryaHub\Database;

use AryaHub\Core\Clock;

/**
 * Applies database/migrations/NNN_name.sql in order. Statements are separated by a line that is exactly "-- @@"
 * (needed because trigger bodies contain semicolons). "{{T}}" expands to the table options.
 *
 * MariaDB cannot roll back DDL: a migration is recorded only after ALL its statements succeed; a failure reports the
 * failing statement and leaves earlier statements in place for inspection.
 *
 * Files named *.optional.sql are best-effort capabilities (e.g. triggers). If the host refuses on privileges they are
 * recorded as 'unavailable' and retried on every run.
 */
final class Migrator
{
    public const TABLE_OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    private const PRIVILEGE_ERRNOS = [1044, 1142, 1227, 1370, 1419];

    public function __construct(private readonly Database $db, private readonly string $dir) {}

    public function ensureBookkeeping(): void
    {
        $this->db->raw('CREATE TABLE IF NOT EXISTS schema_migrations (
            name VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, checksum CHAR(64) CHARACTER SET ascii NOT NULL,
            applied_at DATETIME(3) NOT NULL, PRIMARY KEY (name)) ' . self::TABLE_OPTIONS);
        $this->db->raw("CREATE TABLE IF NOT EXISTS schema_features (
            name VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, status ENUM('enabled','unavailable') NOT NULL,
            detail VARCHAR(500) NULL, checked_at DATETIME(3) NOT NULL, PRIMARY KEY (name)) " . self::TABLE_OPTIONS);
    }

    /** @return list<string> */
    public function files(): array
    {
        $f = array_values(array_filter(scandir($this->dir) ?: [], static fn(string $n): bool => (bool) preg_match('/^\d+_.+\.sql$/', $n)));
        sort($f);
        return $f;
    }

    /** @return list<string> */
    public function statements(string $sql): array
    {
        $out = [];
        foreach (preg_split('/^-- @@\s*$/m', str_replace('{{T}}', self::TABLE_OPTIONS, $sql)) ?: [] as $chunk) {
            $code = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');
            if ($code !== '') {
                $out[] = trim($chunk);
            }
        }
        return $out;
    }

    /** @return array{applied: list<string>, already: int, features: array<string, array{status: string, detail: ?string}>} */
    public function run(): array
    {
        $this->ensureBookkeeping();
        $done = [];
        foreach ($this->db->all('SELECT name, checksum FROM schema_migrations') as $r) { $done[$r['name']] = $r['checksum']; }
        $applied = [];
        $already = 0;
        $features = [];

        foreach ($this->files() as $file) {
            $raw = (string) file_get_contents($this->dir . '/' . $file);
            if (str_ends_with($file, '.optional.sql')) {
                $features += $this->runOptional($file, $raw);
                continue;
            }
            $sum = hash('sha256', $raw);
            if (isset($done[$file])) {
                if ($done[$file] !== $sum) {
                    throw new \RuntimeException("Migration $file was modified after it was applied. Create a new migration instead.");
                }
                $already++;
                continue;
            }
            foreach ($this->statements($raw) as $i => $stmt) {
                try {
                    $this->db->raw($stmt);
                } catch (DatabaseException $e) {
                    throw new \RuntimeException("Migration $file failed at statement " . ($i + 1) . ': ' . $e->getMessage()
                        . ' (MariaDB cannot roll back DDL: inspect the database before retrying.)', 0, $e);
                }
            }
            $this->db->exec('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?, ?, ?)', [$file, $sum, Clock::db()]);
            $applied[] = $file;
        }
        foreach ($this->db->all('SELECT name, status, detail FROM schema_features') as $r) {
            $features[$r['name']] = ['status' => $r['status'], 'detail' => $r['detail']];
        }
        return ['applied' => $applied, 'already' => $already, 'features' => $features];
    }

    /** @return array<string, array{status: string, detail: ?string}> */
    private function runOptional(string $file, string $raw): array
    {
        $feature = (string) preg_replace('/^\d+_(.+)\.optional\.sql$/', '$1', $file);
        $cur = $this->db->value('SELECT status FROM schema_features WHERE name = ?', [$feature]);
        if ($cur === 'enabled') {
            return [];
        }
        try {
            foreach ($this->statements($raw) as $stmt) { $this->db->raw($stmt); }
            $status = 'enabled';
            $detail = null;
        } catch (DatabaseException $e) {
            if (!in_array($e->errno, self::PRIVILEGE_ERRNOS, true)) {
                throw $e;
            }
            $status = 'unavailable';
            $detail = mb_substr($e->getMessage(), 0, 500);
        }
        $this->db->exec('INSERT INTO schema_features (name, status, detail, checked_at) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status), detail = VALUES(detail), checked_at = VALUES(checked_at)', [$feature, $status, $detail, Clock::db()]);
        return [];
    }

    public function featureEnabled(string $feature): bool
    {
        return $this->db->value('SELECT status FROM schema_features WHERE name = ?', [$feature]) === 'enabled';
    }

    /**
     * SQL for importing through phpMyAdmin (which understands DELIMITER). Bookkeeping rows are inserted before the
     * optional trigger section so a host that refuses triggers still ends with a valid, runner-compatible database.
     */
    public function dump(): string
    {
        $o = "-- AryaHub Learning: MariaDB schema (GENERATED by bin/build-schema-dump.php - do not edit).\n"
           . "-- Import into an EMPTY database via phpMyAdmin > Import. Afterwards /setup shows the schema as up to date; create the first administrator on that page.\n"
           . "-- If the final trigger section fails with a privilege error, everything above it is already imported and valid.\n"
           . "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\n\n"
           . "CREATE TABLE schema_migrations (name VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, checksum CHAR(64) CHARACTER SET ascii NOT NULL, applied_at DATETIME(3) NOT NULL, PRIMARY KEY (name)) " . self::TABLE_OPTIONS . ";\n"
           . "CREATE TABLE schema_features (name VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, status ENUM('enabled','unavailable') NOT NULL, detail VARCHAR(500) NULL, checked_at DATETIME(3) NOT NULL, PRIMARY KEY (name)) " . self::TABLE_OPTIONS . ";\n\n"
           . "DELIMITER \$\$\n";
        $inserts = '';
        $optional = '';
        foreach ($this->files() as $file) {
            $raw = (string) file_get_contents($this->dir . '/' . $file);
            $block = '';
            foreach ($this->statements($raw) as $s) { $block .= $s . "\$\$\n"; }
            if (str_ends_with($file, '.optional.sql')) {
                $optional .= "-- optional: $file\n" . $block;
            } else {
                $o .= "-- $file\n" . $block;
                $inserts .= sprintf("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('%s', '%s', UTC_TIMESTAMP(3))\$\$\n", $file, hash('sha256', $raw));
            }
        }
        return $o . $inserts . $optional . "DELIMITER ;\n";
    }
}
