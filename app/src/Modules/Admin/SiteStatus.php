<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Core\Clock;
use AryaHub\Database\Backup;
use AryaHub\Database\Database;
use AryaHub\Version;

/** What the admin needs to see at a glance. Log lines are cut down to time, kind and a scrubbed message: no request data. */
final class SiteStatus
{
    private const MAX_ERRORS = 20;
    private const TAIL_BYTES = 65536;

    public function __construct(private readonly Database $db, private readonly string $storage, private readonly string $migrations) {}

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $active = fn(string $since): int => (int) $this->db->value('SELECT COUNT(DISTINCT user_id) FROM sessions WHERE last_seen_at >= ?', [Clock::plus($since)]);
        $applied = array_column($this->db->all('SELECT name FROM schema_migrations'), 'name');
        // 007 is optional by design and never counts as missing.
        $files = array_filter(array_map('basename', glob($this->migrations . '/*.sql') ?: []), static fn(string $n): bool => !str_ends_with($n, '.optional.sql'));
        return [
            'version' => Version::APP,
            'activeDay' => $active('-1 day'), 'activeWeek' => $active('-7 days'),
            'lastBackupAt' => Backup::latest($this->storage . '/backups'),
            'pendingMigrations' => array_values(array_diff($files, $applied)),
            'errors' => $this->errors(),
        ];
    }

    public static function scrub(string $text): string
    {
        $text = preg_replace(['/[^\s\'"<>]+@[^\s\'"<>]+/u', "/'[^']*'/u", '/"[^"]*"/u', '/\b[A-Fa-f0-9]{24,}\b|\b[A-Za-z0-9_\-+\/=]{32,}\b/', '#(?:[A-Za-z]:)?(?:[\\\\/][\w.\-]+){2,}#'], ['[email]', "'…'", '"…"', '[token]', '[path]'], $text);
        return mb_substr((string) $text, 0, 200);
    }

    /** @return list<array{at: string, level: string, message: string}> newest first */
    private function errors(): array
    {
        $files = glob($this->storage . '/logs/app-*.log') ?: [];
        rsort($files);
        $out = [];
        foreach (array_slice($files, 0, 7) as $file) {
            $size = (int) filesize($file);
            $tail = (string) file_get_contents($file, false, null, max(0, $size - self::TAIL_BYTES));
            foreach (array_reverse(explode("\n", $tail)) as $line) {
                $e = json_decode($line, true);
                if (!is_array($e) || !in_array($e['level'] ?? '', ['error', 'warn'], true)) { continue; }
                $parts = array_filter([$e['msg'] ?? '', $e['class'] ?? '', $e['message'] ?? '', $e['at'] ?? ''], is_string(...));
                $out[] = ['at' => (string) ($e['t'] ?? ''), 'level' => $e['level'], 'message' => self::scrub(implode(' · ', array_filter($parts)))];
                if (count($out) >= self::MAX_ERRORS) { return $out; }
            }
        }
        return $out;
    }
}
