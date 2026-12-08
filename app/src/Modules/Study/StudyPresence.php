<?php
declare(strict_types=1);

namespace AryaHub\Modules\Study;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;

/**
 * "We are studying together": only a number. A row holds a keyed hash of the account and the day, and when it was last
 * seen; no account id, name, session or history. Rows live a few minutes. (Whoever holds both the database and the
 * server secret could still test a hash against the account list while the row exists.)
 */
final class StudyPresence
{
    public const MIGRATION = '020_study_presence.sql';
    private const LIVE_SECONDS = 150;
    private const KEEP_SECONDS = 600;
    private const MIN_SHOWN = 3;

    private ?bool $available = null;

    public function __construct(private readonly Database $db, private readonly string $secret) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    /** One heartbeat; recorded only while a focus session of a student is really running (the administrator is not counted). @return array{count: int|null, below: int} */
    public function beat(string $uid, bool $optedIn): array
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'Run the database migration first.'); }
        if (!$optedIn) { throw HttpException::conflict('TOGETHER_OFF', 'Turn on studying together first.'); }
        $this->purge();
        if ($this->db->value("SELECT 1 FROM focus_sessions WHERE user_id = ? AND status = 'active' AND timer_type NOT IN ('short_break','long_break') AND user_id IN (SELECT id FROM users WHERE role = 'student')", [$uid]) !== null) {
            $this->db->exec('INSERT INTO study_presence (token, seen_at) VALUES (?,?) ON DUPLICATE KEY UPDATE seen_at = VALUES(seen_at)', [$this->token($uid, 0), Clock::db()]);
        }
        $count = (int) $this->db->value('SELECT COUNT(*) FROM study_presence WHERE seen_at >= ?', [Clock::plus('-' . self::LIVE_SECONDS . ' seconds')]);
        return ['count' => $count >= self::MIN_SHOWN ? $count : null, 'below' => self::MIN_SHOWN];
    }

    /** Removes this account's rows, e.g. when the student turns the feature off. */
    public function leave(string $uid): void
    {
        if ($this->available()) { $this->db->exec('DELETE FROM study_presence WHERE token IN (?, ?)', [$this->token($uid, 0), $this->token($uid, 1)]); }
    }

    public function purge(): int
    {
        return $this->available() ? $this->db->exec('DELETE FROM study_presence WHERE seen_at < ?', [Clock::plus('-' . self::KEEP_SECONDS . ' seconds')]) : 0;
    }

    private function token(string $uid, int $daysAgo): string
    {
        return hash_hmac('sha256', 'presence|' . Clock::now()->modify("-$daysAgo days")->format('Y-m-d') . '|' . $uid, $this->secret);
    }
}
