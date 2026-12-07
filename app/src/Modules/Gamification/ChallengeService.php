<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Audit\AuditLog;

/**
 * Challenge progress is NEVER set by a client: it is recomputed from real data inside the participation window
 * (max(challenge start, joined at) .. min(challenge end, now)). Quiz challenges count DISTINCT quizzes, so repeating one quiz does nothing.
 */
final class ChallengeService
{
    public const TYPES = ['quizzes_completed', 'tasks_completed', 'focus_minutes', 'assignments_completed', 'quizzes_created'];

    public function __construct(private readonly Database $db, private readonly EventRecorder $events, private readonly XpService $xp, private readonly AuditLog $audit) {}

    /** @param array<string, mixed> $c */
    private static function phase(array $c): string
    {
        $now = Clock::db();
        return $now < $c['start_at'] ? 'upcoming' : ($now > $c['end_at'] ? 'finished' : 'running');
    }

    /** @param array<string, mixed> $c @param array<string, mixed> $p */
    private function measure(array $c, array $p, string $uid): int
    {
        $from = max($c['start_at'], $p['started_at']); $to = min($c['end_at'], Clock::db());
        $cfg = json_decode((string) $c['config'], true) ?: [];
        $min = (float) ($cfg['minPercentage'] ?? 0);
        $q = fn(string $sql, array $x = []): int => (int) $this->db->value($sql, [$uid, $from, $to, ...$x]);
        return match ($c['challenge_type']) {
            'quizzes_completed' => $q("SELECT COUNT(DISTINCT v.quiz_id) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE a.user_id = ? AND a.status = 'submitted' AND a.submitted_at BETWEEN ? AND ? AND a.correct_count + a.incorrect_count > 0 AND a.percentage >= ?", [$min]),
            'tasks_completed' => $q("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND status = 'completed' AND completed_at BETWEEN ? AND ?"),
            'focus_minutes' => $q("SELECT FLOOR(COALESCE(SUM(focus_seconds), 0) / 60) FROM focus_sessions WHERE user_id = ? AND status = 'completed' AND timer_type NOT IN ('short_break','long_break') AND ended_at BETWEEN ? AND ?"),
            'assignments_completed' => $q("SELECT COUNT(*) FROM assignment_user_states WHERE user_id = ? AND status = 'completed' AND completed_at BETWEEN ? AND ?"),
            'quizzes_created' => $q("SELECT COUNT(*) FROM quizzes WHERE created_by = ? AND quiz_type = 'community' AND visibility = 'public' AND published_at BETWEEN ? AND ?"),
            default => 0,
        };
    }

    /** Recomputes the caller's active participations and completes (and rewards) those that reached the target. */
    public function refresh(string $userId): void
    {
        $rows = $this->db->all("SELECT p.id AS pid, p.progress, p.started_at, c.* FROM challenge_participations p JOIN challenges c ON c.id = p.challenge_id WHERE p.user_id = ? AND p.status = 'active' AND c.status IN ('active','ended')", [$userId]);
        foreach ($rows as $r) {
            $now = $this->measure($r, ['started_at' => $r['started_at']], $userId);
            if ($now >= (int) $r['target']) {
                $this->db->exec("UPDATE challenge_participations SET progress = ?, status = 'completed', completed_at = ? WHERE id = ? AND status = 'active'", [min($now, (int) $r['target']), Clock::db(), $r['pid']]);
                $this->events->record($userId, 'challenge_completed', null, 'challenge', $r['id'], [], 'challenge_completed:' . $r['pid']);
                $this->xp->award($userId, (int) $r['reward_xp'], 'challenge', $r['id'], 'challenge_completed', 'challenge_completed:' . $r['pid']);
            } elseif ($now !== (int) $r['progress']) {
                $this->db->exec('UPDATE challenge_participations SET progress = ? WHERE id = ?', [$now, $r['pid']]);
            }
        }
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function present(array $r): array
    {
        return ['id' => $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'type' => $r['challenge_type'], 'target' => (int) $r['target'], 'rewardXp' => (int) $r['reward_xp'],
            'startAt' => Clock::iso($r['start_at']), 'endAt' => Clock::iso($r['end_at']), 'phase' => self::phase($r), 'config' => json_decode((string) $r['config'], true) ?: new \stdClass(),
            'joined' => ($r['pid'] ?? null) !== null, 'progress' => (int) ($r['progress'] ?? 0), 'completed' => ($r['pstatus'] ?? null) === 'completed', 'completedAt' => Clock::iso($r['completed_at'] ?? null)];
    }

    /** @return list<array<string, mixed>> */
    public function listFor(string $userId): array
    {
        $this->refresh($userId);
        return array_map($this->present(...), $this->db->all("SELECT c.*, p.id AS pid, p.progress, p.status AS pstatus, p.completed_at FROM challenges c LEFT JOIN challenge_participations p ON p.challenge_id = c.id AND p.user_id = ? WHERE c.status IN ('active','ended') ORDER BY c.end_at DESC, c.id LIMIT 100", [$userId]));
    }

    /** @return array<string, mixed> */
    public function join(string $userId, string $challengeId): array
    {
        $c = $this->db->one("SELECT * FROM challenges WHERE id = ? AND status IN ('active','ended')", [$challengeId]) ?? throw HttpException::notFound('Challenge not found.');
        if ($c['status'] !== 'active' || self::phase($c) !== 'running') { throw HttpException::conflict('NOT_JOINABLE', 'This challenge is not open for joining.'); }
        $pid = Ids::uuidv7();
        if ($this->db->exec('INSERT INTO challenge_participations (id, challenge_id, user_id, started_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE id = id', [$pid, $challengeId, $userId, Clock::db()]) === 1) {
            $this->events->record($userId, 'challenge_started', null, 'challenge', $challengeId, [], 'challenge_started:' . $challengeId . ':' . $userId);
        }
        $this->refresh($userId);
        return $this->detail($userId, $challengeId);
    }

    /** @return array<string, mixed> */
    public function detail(string $userId, string $challengeId): array
    {
        $this->refresh($userId);
        $r = $this->db->one("SELECT c.*, p.id AS pid, p.progress, p.status AS pstatus, p.completed_at FROM challenges c LEFT JOIN challenge_participations p ON p.challenge_id = c.id AND p.user_id = ? WHERE c.id = ? AND c.status IN ('active','ended')", [$userId, $challengeId]) ?? throw HttpException::notFound('Challenge not found.');
        return $this->present($r);
    }

    // ---- administration ----

    /** @return list<array<string, mixed>> */
    public function adminList(): array
    {
        return array_map(fn(array $r): array => $this->present($r) + ['status' => $r['status'], 'participants' => (int) $r['n'], 'completions' => (int) $r['done']],
            $this->db->all("SELECT c.*, (SELECT COUNT(*) FROM challenge_participations p WHERE p.challenge_id = c.id) AS n, (SELECT COUNT(*) FROM challenge_participations p WHERE p.challenge_id = c.id AND p.status = 'completed') AS done FROM challenges c ORDER BY c.created_at DESC LIMIT 200"));
    }

    /** @param array<string, mixed> $in validated body @return array<string, mixed> */
    public function create(string $actorId, array $in): array
    {
        $start = Clock::parseIso($in['startAt']) ?? throw HttpException::validation([['field' => 'startAt', 'message' => 'Use an ISO date-time.']]);
        $end = Clock::parseIso($in['endAt']) ?? throw HttpException::validation([['field' => 'endAt', 'message' => 'Use an ISO date-time.']]);
        if ($end <= $start) { throw HttpException::validation([['field' => 'endAt', 'message' => 'Must be after startAt.']]); }
        $id = Ids::uuidv7(); $now = Clock::db();
        $this->db->exec('INSERT INTO challenges (id, title, description, challenge_type, target, config, start_at, end_at, status, reward_xp, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$id, $in['title'], $in['description'] ?? null, $in['type'], $in['target'], json_encode($in['config'] ?? new \stdClass(), JSON_THROW_ON_ERROR), $start, $end, $in['status'] ?? 'draft', $in['rewardXp'] ?? 0, $actorId, $now, $now]);
        $this->audit->audit($actorId, 'challenge.created', 'challenge', $id, ['type' => $in['type'], 'target' => $in['target']]);
        return $this->present($this->db->one('SELECT * FROM challenges WHERE id = ?', [$id]));
    }

    /** @param array<string, mixed> $in validated partial body @return array<string, mixed> */
    public function update(string $actorId, string $id, array $in): array
    {
        $c = $this->db->one('SELECT * FROM challenges WHERE id = ?', [$id]) ?? throw HttpException::notFound('Challenge not found.');
        $set = []; $p = [];
        $map = ['title' => 'title', 'description' => 'description', 'status' => 'status', 'rewardXp' => 'reward_xp'];
        foreach ($map as $k => $col) { if (array_key_exists($k, $in)) { $set[] = "$col = ?"; $p[] = $in[$k]; } }
        $joined = (int) $this->db->value('SELECT COUNT(*) FROM challenge_participations WHERE challenge_id = ?', [$id]);
        foreach (['type' => 'challenge_type', 'target' => 'target', 'config' => 'config', 'startAt' => 'start_at', 'endAt' => 'end_at'] as $k => $col) {
            if (!array_key_exists($k, $in)) { continue; }
            if ($joined > 0) { throw HttpException::conflict('HAS_PARTICIPANTS', "'$k' cannot change once students joined; create a new challenge."); }   // rules must not move under participants
            $set[] = "$col = ?"; $p[] = $k === 'config' ? json_encode($in[$k], JSON_THROW_ON_ERROR) : (in_array($k, ['startAt', 'endAt'], true) ? (Clock::parseIso($in[$k]) ?? throw HttpException::validation([['field' => $k, 'message' => 'Use an ISO date-time.']])) : $in[$k]);
        }
        if ($set === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        $this->db->exec('UPDATE challenges SET ' . implode(', ', $set) . ', updated_at = ? WHERE id = ?', [...$p, Clock::db(), $id]);
        $row = $this->db->one('SELECT * FROM challenges WHERE id = ?', [$id]);
        if ($row['end_at'] <= $row['start_at']) { throw HttpException::validation([['field' => 'endAt', 'message' => 'Must be after startAt.']]); }
        $this->audit->audit($actorId, 'challenge.updated', 'challenge', $id, ['fields' => array_keys($in)]);
        return $this->present($row);
    }
}
