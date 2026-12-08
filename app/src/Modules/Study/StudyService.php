<?php
declare(strict_types=1);

namespace AryaHub\Modules\Study;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Workspace\FocusService;

/**
 * The study room around the existing focus timer: time is measured by FocusService only. This adds the student's settings,
 * the opening and closing ritual (migration 018) and the day's summary. Without the migration the room still runs sessions;
 * settings and ritual are simply not kept.
 */
final class StudyService
{
    public const MIGRATION = '018_study_room.sql';
    private const ZONE = 'Asia/Tehran';
    private const BREAKS = "('short_break','long_break')";
    private const TYPES = ['pomodoro' => 'focus_25', 'deep' => 'focus_50', 'custom' => 'custom'];
    public const MOODS = ['calm', 'energetic', 'tired', 'anxious'];
    /** setting => allowed values (list) or [min, max]; the first value or the third entry is the default */
    public const SETTINGS = [
        'face' => ['digital', 'flip', 'analog', 'ring', 'minimal'],
        'font' => ['mono', 'round', 'narrow', 'bold', 'digital'],
        'color' => ['saffron', 'indigo', 'sage', 'clay', 'paper'],
        'size' => ['medium', 'small', 'large'],
        'rhythm' => ['pomodoro', 'deep', 'custom'],
        'scene' => ['none', 'rain', 'cafe', 'fireplace', 'library', 'forest', 'city'],
        'power' => ['auto', 'low', 'full'],
        'plant' => StudyWorld::SPECIES,
        'volume' => ['medium', 'soft', 'loud'],
    ];
    public const FLAGS = ['seconds' => true, 'chime' => true, 'together' => false];
    public const NUMBERS = ['focusMinutes' => [5, 180, 30], 'breakMinutes' => [1, 60, 5]];

    private ?bool $available = null;

    public function __construct(private readonly Database $db, private readonly FocusService $focus, private readonly StudyWorld $world,
        private readonly StudyRewards $rewards, private readonly StudyPresence $presence) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    /** @return array<string, mixed> every setting, stored values over defaults, anything unknown dropped */
    public function settings(string $uid): array
    {
        $stored = $this->available() ? json_decode((string) $this->db->value('SELECT settings FROM study_prefs WHERE user_id = ?', [$uid]), true) : null;
        $stored = is_array($stored) ? $stored : [];
        $out = [];
        foreach (self::SETTINGS as $k => $allowed) { $out[$k] = in_array($stored[$k] ?? null, $allowed, true) ? $stored[$k] : $allowed[0]; }
        foreach (self::FLAGS as $k => $default) { $out[$k] = is_bool($stored[$k] ?? null) ? $stored[$k] : $default; }
        foreach (self::NUMBERS as $k => [$min, $max, $default]) { $v = $stored[$k] ?? null; $out[$k] = is_int($v) && $v >= $min && $v <= $max ? $v : $default; }
        return $out;
    }

    /** The administrator may choose every look; students go by their level. @param array<string, mixed> $changes validated @return array<string, mixed> */
    public function saveSettings(string $uid, array $changes, bool $admin = false): array
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'The study room settings need database migration ' . self::MIGRATION . '.'); }
        $current = $this->settings($uid);
        if (!$admin) { $this->rewards->assertOpen($uid, $changes, $current); }
        $all = array_replace($current, $changes);
        $this->db->exec('INSERT INTO study_prefs (user_id, settings, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE settings = VALUES(settings), updated_at = VALUES(updated_at)',
            [$uid, json_encode($all, JSON_THROW_ON_ERROR), Clock::db()]);
        if (!$all['together']) { $this->presence->leave($uid); }
        return $all;
    }

    /** @param array<string, mixed> $in validated @return array<string, mixed> */
    public function start(string $uid, array $in, bool $admin = false): array
    {
        $rhythm = $in['rhythm'];
        $subject = $in['subjectId'] ?? null;
        if ($subject !== null && $this->db->one("SELECT 1 FROM subjects WHERE id = ? AND status = 'active'", [$subject]) === null) {
            throw HttpException::validation([['field' => 'subjectId', 'message' => 'Unknown subject.']]);
        }
        $break = $rhythm === 'pomodoro' ? 5 : ($rhythm === 'deep' ? 10 : ($in['breakMinutes'] ?? self::NUMBERS['breakMinutes'][2]));
        $focus = ['timerType' => self::TYPES[$rhythm]] + array_intersect_key($in, ['taskId' => 1, 'assignmentId' => 1]);
        if ($rhythm === 'custom') { $focus['plannedMinutes'] = $in['minutes'] ?? self::NUMBERS['focusMinutes'][2]; }
        $intention = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['intention'] ?? '')));

        $this->db->transaction(function () use ($uid, $focus, $rhythm, $break, $intention, $in, $subject): void {
            $session = $this->focus->start($uid, $focus);
            $this->world->plant($uid, $session['id'], $this->settings($uid)['plant']);
            if ($this->available()) {
                $this->db->exec('INSERT INTO study_sessions (focus_session_id, user_id, rhythm, break_minutes, intention, mood, subject_id, created_at) VALUES (?,?,?,?,?,?,?,?)',
                    [$session['id'], $uid, $rhythm, $break, $intention === '' ? null : $intention, $in['mood'] ?? null, $subject, Clock::db()]);
            }
        });
        return $this->state($uid, $admin);
    }

    /** @return array<string, mixed>|null */
    private function details(string $sessionId): ?array
    {
        if (!$this->available()) { return null; }
        $r = $this->db->one('SELECT rhythm, break_minutes, intention, mood, reflection, subject_id FROM study_sessions WHERE focus_session_id = ?', [$sessionId]);
        return $r === null ? null : ['rhythm' => $r['rhythm'], 'breakMinutes' => (int) $r['break_minutes'], 'intention' => $r['intention'], 'mood' => $r['mood'],
            'reflection' => $r['reflection'] === null ? null : (int) $r['reflection'], 'subjectId' => $r['subject_id']];
    }

    /** @return array<string, mixed> what the room shows when it opens */
    public function state(string $uid, bool $admin = false): array
    {
        // Cron may not be set up: old presence rows also go whenever anyone opens the room (one indexed DELETE).
        $this->presence->purge();
        $current = $this->focus->current($uid);
        if ($current !== null && in_array($current['timerType'], ['short_break', 'long_break'], true)) { $current = null; }
        return ['available' => $this->available(), 'worldAvailable' => $this->world->available(), 'settings' => $this->settings($uid), 'session' => $current === null ? null : $current + ['study' => $this->details($current['id']), 'plant' => $this->world->plantOf($uid, $current['id'])],
            'level' => $this->rewards->level($uid)['level'], 'locks' => $admin ? [] : StudyRewards::LOCKS, 'togetherAvailable' => $this->available() && $this->presence->available(),
            'today' => $this->today($uid), 'bestDayMinutes' => $this->bestDay($uid), 'serverTime' => Clock::iso(Clock::db())];
    }

    /** Studied seconds per Tehran day over the last 400 days. Cancelled sessions and breaks do not count. @return array<string, array{seconds: int, rounds: int, longest: int}> */
    private function days(string $uid, ?string $exceptId = null): array
    {
        $zone = new \DateTimeZone(self::ZONE);
        $utc = new \DateTimeZone('UTC');
        $out = [];
        foreach ($this->db->all("SELECT id, status, focus_seconds, started_at FROM focus_sessions WHERE user_id = ? AND status IN ('completed','interrupted') AND timer_type NOT IN " . self::BREAKS . ' AND started_at >= ?', [$uid, Clock::plus('-400 days')]) as $r) {
            if ($r['id'] === $exceptId) { continue; }
            $day = (new \DateTimeImmutable($r['started_at'], $utc))->setTimezone($zone)->format('Y-m-d');
            $out[$day] ??= ['seconds' => 0, 'rounds' => 0, 'longest' => 0];
            $out[$day]['seconds'] += (int) $r['focus_seconds'];
            $out[$day]['rounds'] += $r['status'] === 'completed' ? 1 : 0;
            $out[$day]['longest'] = max($out[$day]['longest'], (int) $r['focus_seconds']);
        }
        return $out;
    }

    private function todayKey(): string { return Clock::now()->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d'); }

    private function bestDay(string $uid): int
    {
        return intdiv(max([0, ...array_column($this->days($uid), 'seconds')]), 60);
    }

    /** @return array{minutes: int, rounds: int} */
    private function today(string $uid): array
    {
        $d = $this->days($uid)[$this->todayKey()] ?? null;
        return ['minutes' => intdiv($d['seconds'] ?? 0, 60), 'rounds' => $d['rounds'] ?? 0];
    }

    /** The closing screen of one ended session. @return array<string, mixed> */
    public function summary(string $uid, string $id): array
    {
        $s = $this->db->one('SELECT * FROM focus_sessions WHERE id = ? AND user_id = ?', [$id, $uid]) ?? throw HttpException::notFound('Focus session not found.');
        if (in_array($s['status'], ['active', 'paused'], true)) { throw HttpException::conflict('NOT_ENDED', 'This session is still running.'); }
        $before = $this->days($uid, $id);
        $now = $this->days($uid);
        $key = $this->todayKey();
        $bestBefore = 0; $longestBefore = 0;
        foreach ($before as $day => $d) {
            if ($day !== $key) { $bestBefore = max($bestBefore, $d['seconds']); }
            $longestBefore = max($longestBefore, $d['longest']);
        }
        $todaySeconds = $now[$key]['seconds'] ?? 0;
        $seconds = (int) $s['focus_seconds'];
        $counted = $s['status'] !== 'cancelled';
        return [
            'status' => $s['status'], 'minutes' => intdiv($seconds, 60), 'today' => ['minutes' => intdiv($todaySeconds, 60), 'rounds' => $now[$key]['rounds'] ?? 0],
            // a record needs something to beat: the first day of all is not one
            'record' => ['bestDayMinutes' => intdiv(max($bestBefore, $todaySeconds), 60), 'newBestDay' => $counted && $bestBefore > 0 && $todaySeconds > $bestBefore,
                'longestMinutes' => intdiv(max($longestBefore, $counted ? $seconds : 0), 60), 'newLongest' => $counted && $longestBefore > 0 && $seconds > $longestBefore],
            'study' => $this->details($id), 'plant' => $this->world->plantOf($uid, $id),
        ];
    }

    /** @return array<string, mixed> */
    public function progress(string $uid): array { return $this->rewards->progress($uid, $this->available()); }

    /** @return array{count: int|null, below: int} */
    public function together(string $uid): array { return $this->presence->beat($uid, $this->settings($uid)['together']); }

    public function reflect(string $uid, string $id, int $value): void
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'Run the database migration first.'); }
        $row = $this->db->one("SELECT 1 FROM study_sessions s JOIN focus_sessions f ON f.id = s.focus_session_id WHERE s.focus_session_id = ? AND s.user_id = ? AND f.status NOT IN ('active','paused')", [$id, $uid]);
        if ($row === null) { throw HttpException::notFound('Study session not found.'); }
        $this->db->exec('UPDATE study_sessions SET reflection = ? WHERE focus_session_id = ?', [$value, $id]);
    }
}
