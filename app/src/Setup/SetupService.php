<?php
declare(strict_types=1);

namespace AryaHub\Setup;

use AryaHub\Core\Config;
use AryaHub\Database\Database;
use AryaHub\Database\Migrator;

/**
 * Web-based migration runner for hosting without SSH (served at /setup, disabled unless config 'setup_token' is set).
 * Refuses to touch a database that holds unrelated tables.
 */
final class SetupService
{
    public function __construct(private readonly Config $config, private readonly Database $db, private readonly Migrator $migrator) {}

    public function enabled(): bool { return $this->config->setupToken() !== null; }

    public function tokenMatches(string $given): bool
    {
        $t = $this->config->setupToken();
        return $t !== null && hash_equals(hash('sha256', $t), hash('sha256', $given));
    }

    /** @return array{name: string, ok: bool, blocking: bool, detail: string}[] */
    public function preflight(): array
    {
        $c = [];
        $add = static function (string $n, bool $ok, string $d, bool $blocking = true) use (&$c): void { $c[] = ['name' => $n, 'ok' => $ok, 'blocking' => $blocking, 'detail' => $d]; };
        $add('PHP 8.2 or newer (8.4 target)', version_compare(PHP_VERSION, '8.2.0', '>='), PHP_VERSION);
        foreach (['mysqli', 'mbstring', 'json'] as $ext) {
            $add("PHP extension $ext", extension_loaded($ext), extension_loaded($ext) ? 'loaded' : 'missing: enable it in cPanel > Select PHP Version');
        }
        $add('Argon2id available (used from Stage 3)', defined('PASSWORD_ARGON2ID'), defined('PASSWORD_ARGON2ID') ? 'yes' : 'no: a bcrypt fallback will be used', false);
        try {
            $ver = $this->db->serverVersion();
            $add('Database connection', true, 'connected');
            $v = preg_replace('/^5\.5\.5-/', '', $ver) ?? $ver;   // MariaDB replication-compat prefix
            $ok = stripos($ver, 'mariadb') !== false && preg_match('/^(\d+)\.(\d+)/', $v, $m) === 1 && ((int) $m[1] > 10 || ((int) $m[1] === 10 && (int) $m[2] >= 7));
            $add('MariaDB 10.7+ (needs the UUID column type)', $ok, $ver);
            $tables = array_column($this->db->all('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()'), 't');
            $foreign = in_array('schema_migrations', $tables, true) ? [] : $tables;
            $add('Database is empty or already an AryaHub database', $foreign === [],
                $foreign === [] ? count($tables) . ' existing tables'
                : 'contains unrelated tables (' . implode(', ', array_slice($foreign, 0, 6)) . (count($foreign) > 6 ? ', ...' : '') . '). Create a NEW dedicated database in cPanel > MySQL Databases and put it in config.php.');
        } catch (\Throwable $e) {
            $add('Database connection', false, 'failed (MariaDB error ' . ($e instanceof \AryaHub\Database\DatabaseException ? $e->errno : '?') . '). Check db.host/name/user/pass in config.php.');
        }
        $dir = $this->config->storagePath();
        $add('storage/ is writable', is_dir($dir) && is_writable($dir), $dir);
        return $c;
    }

    public function blocked(): bool
    {
        foreach ($this->preflight() as $c) { if ($c['blocking'] && !$c['ok']) { return true; } }
        return false;
    }

    public function adminExists(): bool
    {
        try {
            return $this->db->one("SELECT 1 FROM users WHERE role = 'admin' LIMIT 1") !== null;
        } catch (\Throwable) {
            return false;   // table not created yet
        }
    }

    /** @return list<string> migration files not yet applied (empty when the schema bookkeeping table does not exist yet means all) */
    public function pending(): array
    {
        $files = array_values(array_filter($this->migrator->files(), static fn(string $f): bool => !str_ends_with($f, '.optional.sql')));
        try {
            $done = array_column($this->db->all('SELECT name FROM schema_migrations'), 'name');
        } catch (\Throwable) {
            $done = [];
        }
        return array_values(array_diff($files, $done));
    }

    /** @return array{applied: list<string>, already: int, features: array<string, array{status: string, detail: ?string}>} */
    public function run(): array
    {
        if ($this->blocked()) { throw new \RuntimeException('Pre-flight checks failed; nothing was changed.'); }
        return $this->migrator->run();
    }

    // Failed-token throttle lives in a file: the rate_limits table does not exist before the first migration.
    private function attemptsFile(): string { return $this->config->storagePath() . '/cache/setup-attempts.json'; }

    public function throttled(): bool
    {
        $d = is_file($this->attemptsFile()) ? json_decode((string) file_get_contents($this->attemptsFile()), true) : null;
        return is_array($d) && ($d['count'] ?? 0) >= 10 && (time() - (int) ($d['last'] ?? 0)) < 900;
    }

    public function recordFailure(): void
    {
        $d = is_file($this->attemptsFile()) ? json_decode((string) file_get_contents($this->attemptsFile()), true) : null;
        $d = is_array($d) && (time() - (int) ($d['last'] ?? 0)) < 900 ? $d : ['count' => 0];
        @file_put_contents($this->attemptsFile(), json_encode(['count' => (int) $d['count'] + 1, 'last' => time()]), LOCK_EX);
    }

    public function clearFailures(): void
    {
        if (is_file($this->attemptsFile())) { unlink($this->attemptsFile()); }
    }
}
