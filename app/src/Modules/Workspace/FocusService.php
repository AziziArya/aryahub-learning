<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Gamification\Gamification;

/**
 * Focus time is what the SERVER measured between explicit start/pause/resume/finish calls, never what the browser reports and never
 * tab-open time. One live session per user (UNIQUE live_flag). Rules:
 *  - effective focus = stored focus_seconds + (now - last_resumed_at) while active; capped at the planned length
 *  - an active session that reaches its planned length completes by itself (on the next read/action, or by cron) with focus = planned
 *  - finish: completed when focus >= 90% of planned, otherwise 'interrupted' (recorded, never rewarded); cancel: 'cancelled'
 *  - while paused, last_resumed_at holds the moment of pausing; a session paused for over 12 h becomes 'interrupted'
 */
final class FocusService
{
    public const PRESETS = ['focus_25' => 1500, 'focus_50' => 3000, 'short_break' => 300, 'long_break' => 900];
    private const COMPLETE_RATIO = 0.9;
    private const PAUSE_LIMIT = 43200;

    public function __construct(private readonly Database $db, private readonly EventRecorder $events, private readonly Gamification $gam, private readonly SourceGuard $src) {}

    /** @param array<string, mixed> $s */
    private static function effective(array $s): int
    {
        $run = $s['status'] === 'active' && $s['last_resumed_at'] !== null ? intdiv(max(0, Clock::nowMs() - Clock::ms($s['last_resumed_at'])), 1000) : 0;
        return min((int) $s['planned_seconds'], (int) $s['focus_seconds'] + $run);
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    public static function present(array $s): array
    {
        $live = in_array($s['status'], ['active', 'paused'], true); $eff = $live ? self::effective($s) : (int) $s['focus_seconds'];
        return ['id' => $s['id'], 'timerType' => $s['timer_type'], 'status' => $s['status'], 'plannedSeconds' => (int) $s['planned_seconds'], 'focusSeconds' => $eff, 'remainingSeconds' => $live ? max(0, (int) $s['planned_seconds'] - $eff) : null,
            'startedAt' => Clock::iso($s['started_at']), 'endedAt' => Clock::iso($s['ended_at']), 'taskId' => $s['task_id'], 'quizId' => $s['quiz_id'], 'assignmentId' => $s['assignment_id'], 'resourceId' => $s['resource_id'], 'goalId' => $s['goal_id']];
    }

    /** Finishes a session that ran out (or was abandoned while paused). Caller holds the row lock. @param array<string, mixed> $s @return array<string, mixed> fresh row */
    private function settleRow(array $s): array
    {
        if ($s['status'] === 'active' && self::effective($s) >= (int) $s['planned_seconds']) {
            $left = (int) $s['planned_seconds'] - (int) $s['focus_seconds'];
            $this->end($s, 'completed', (int) $s['planned_seconds'], Clock::plus("+$left seconds", $s['last_resumed_at']));
        } elseif ($s['status'] === 'paused' && $s['last_resumed_at'] !== null && Clock::now()->getTimestamp() - Clock::ts($s['last_resumed_at']) > self::PAUSE_LIMIT) {
            $this->end($s, 'interrupted', (int) $s['focus_seconds'], Clock::db());
        }
        return $this->db->one('SELECT * FROM focus_sessions WHERE id = ?', [$s['id']]);
    }

    /** @param array<string, mixed> $s */
    private function end(array $s, string $status, int $focusSeconds, string $endedAt): void
    {
        $this->db->exec('UPDATE focus_sessions SET status = ?, focus_seconds = ?, ended_at = ?, last_resumed_at = NULL WHERE id = ?', [$status, $focusSeconds, $endedAt, $s['id']]);
        if ($status === 'completed') {
            $this->events->record($s['user_id'], 'focus_completed', null, 'focus_session', $s['id'], ['timerType' => $s['timer_type'], 'plannedSeconds' => (int) $s['planned_seconds'], 'focusSeconds' => $focusSeconds], 'focus_completed:' . $s['id']);
            $this->gam->onFocusCompleted($s['user_id'], ['id' => $s['id'], 'timer_type' => $s['timer_type'], 'focus_seconds' => $focusSeconds]);
        }
    }

    /** @param array<string, mixed> $in validated @return array<string, mixed> */
    public function start(string $uid, array $in): array
    {
        $type = $in['timerType'];
        if ($type === 'custom') {
            $mins = $in['plannedMinutes'] ?? throw HttpException::validation([['field' => 'plannedMinutes', 'message' => 'Required for a custom timer (1-180).']]);
            if ($mins < 1 || $mins > 180) { throw HttpException::validation([['field' => 'plannedMinutes', 'message' => 'Use 1 to 180 minutes.']]); }
            $planned = $mins * 60;
        } else {
            if (isset($in['plannedMinutes'])) { throw HttpException::validation([['field' => 'plannedMinutes', 'message' => 'Only for custom timers.']]); }
            $planned = self::PRESETS[$type];
        }
        $links = [];
        foreach (['taskId' => 'task', 'quizId' => 'quiz', 'assignmentId' => 'assignment', 'resourceId' => 'resource', 'goalId' => 'goal'] as $f => $t) {
            if (isset($in[$f])) { $this->src->resolve($uid, $t, $in[$f], $f); }
            $links[$f] = $in[$f] ?? null;
        }
        $id = Ids::uuidv7(); $now = Clock::db();
        try {
            $this->db->transaction(function () use ($uid, $id, $type, $planned, $links, $now): void {
                $live = $this->db->one("SELECT * FROM focus_sessions WHERE user_id = ? AND status IN ('active','paused') FOR UPDATE", [$uid]);
                if ($live !== null) { $this->settleRow($live); }   // a finished-but-unseen session must not block a new one
                $this->db->exec("INSERT INTO focus_sessions (id, user_id, timer_type, status, planned_seconds, focus_seconds, started_at, last_resumed_at, task_id, quiz_id, assignment_id, resource_id, goal_id, created_at) VALUES (?,?,?,'active',?,0,?,?,?,?,?,?,?,?)",
                    [$id, $uid, $type, $planned, $now, $now, $links['taskId'], $links['quizId'], $links['assignmentId'], $links['resourceId'], $links['goalId'], $now]);
                $this->events->record($uid, 'focus_started', null, 'focus_session', $id, ['timerType' => $type, 'plannedSeconds' => $planned], 'focus_started:' . $id);
            });
        } catch (DatabaseException $e) {
            if ($e->isDuplicateKey()) { throw HttpException::conflict('FOCUS_ALREADY_RUNNING', 'Finish or cancel your current focus session first.'); }
            throw $e;
        }
        return self::present($this->db->one('SELECT * FROM focus_sessions WHERE id = ?', [$id]));
    }

    /** @return array<string, mixed>|null */
    public function current(string $uid): ?array
    {
        return $this->db->transaction(function () use ($uid): ?array {
            $s = $this->db->one("SELECT * FROM focus_sessions WHERE user_id = ? AND status IN ('active','paused') FOR UPDATE", [$uid]);
            if ($s === null) { return null; }
            $s = $this->settleRow($s);
            return in_array($s['status'], ['active', 'paused'], true) ? self::present($s) : null;
        });
    }

    /** @return array<string, mixed> */
    public function act(string $uid, string $id, string $action): array
    {
        return $this->db->transaction(function () use ($uid, $id, $action): array {
            $s = $this->db->one('SELECT * FROM focus_sessions WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $uid]) ?? throw HttpException::notFound('Focus session not found.');
            if (in_array($s['status'], ['active', 'paused'], true)) { $s = $this->settleRow($s); }
            if (!in_array($s['status'], ['active', 'paused'], true)) {
                if ($action === 'finish' && $s['status'] === 'completed') { return self::present($s); }   // a retried finish is harmless
                throw HttpException::conflict('SESSION_ENDED', 'This focus session has already ended.');
            }
            $eff = self::effective($s); $now = Clock::db();
            switch ($action) {
                case 'pause':
                    if ($s['status'] !== 'active') { throw HttpException::conflict('NOT_RUNNING', 'The session is already paused.'); }
                    $this->db->exec("UPDATE focus_sessions SET status = 'paused', focus_seconds = ?, last_resumed_at = ? WHERE id = ?", [$eff, $now, $id]); break;
                case 'resume':
                    if ($s['status'] !== 'paused') { throw HttpException::conflict('NOT_PAUSED', 'The session is not paused.'); }
                    $this->db->exec("UPDATE focus_sessions SET status = 'active', last_resumed_at = ? WHERE id = ?", [$now, $id]); break;
                case 'finish':
                    $this->end($s, $eff >= (int) $s['planned_seconds'] * self::COMPLETE_RATIO ? 'completed' : 'interrupted', $eff, $now); break;
                case 'cancel':
                    $this->end($s, 'cancelled', $eff, $now); break;
            }
            return self::present($this->db->one('SELECT * FROM focus_sessions WHERE id = ?', [$id]));
        });
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function history(string $uid, int $page, int $size): array
    {
        $rows = $this->db->all("SELECT * FROM focus_sessions WHERE user_id = ? AND status NOT IN ('active','paused') ORDER BY started_at DESC, id LIMIT ? OFFSET ?", [$uid, $size, ($page - 1) * $size]);
        return ['items' => array_map(self::present(...), $rows), 'total' => (int) $this->db->value("SELECT COUNT(*) FROM focus_sessions WHERE user_id = ? AND status NOT IN ('active','paused')", [$uid])];
    }

    /** Cron: settle sessions nobody looked at. @return int sessions ended */
    public function sweep(): int
    {
        $n = 0;
        foreach ($this->db->all("SELECT id FROM focus_sessions WHERE status IN ('active','paused') AND started_at < ? LIMIT 500", [Clock::plus('-1 minute')]) as $r) {
            $n += $this->db->transaction(function () use ($r): int {
                $s = $this->db->one("SELECT * FROM focus_sessions WHERE id = ? AND status IN ('active','paused') FOR UPDATE", [$r['id']]);
                return $s !== null && !in_array($this->settleRow($s)['status'], ['active', 'paused'], true) ? 1 : 0;
            });
        }
        return $n;
    }
}
