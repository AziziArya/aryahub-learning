<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Modules\Academic\AcademicService;
use AryaHub\Modules\Gamification\Gamification;

/** The student's own progress over a window. Plain counts a student can act on ("4 of 5 planned tasks"), no ranking against others. */
final class ProgressService
{
    private const RECENT = ['quiz_submitted', 'assignment_completed', 'task_completed', 'focus_completed', 'note_created', 'community_quiz_created', 'challenge_completed', 'badge_awarded'];

    public function __construct(private readonly Database $db, private readonly Gamification $gam) {}

    /** @return array<string, mixed> */
    public function summary(string $uid, int $days): array
    {
        $now = Clock::db(); $since = Clock::plus("-$days days"); $prevSince = Clock::plus('-' . (2 * $days) . ' days');
        $q = fn(string $sql, array $p = []) => $this->db->one($sql, $p) ?? [];
        $quiz = fn(string $from, string $to) => $q("SELECT COUNT(*) AS n, COUNT(DISTINCT v.quiz_id) AS quizzes, ROUND(AVG(a.percentage), 1) AS avg, MAX(a.percentage) AS best FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE a.user_id = ? AND a.status = 'submitted' AND a.submitted_at > ? AND a.submitted_at <= ?", [$uid, $from, $to]);
        $cur = $quiz($since, $now); $prev = $quiz($prevSince, $since);
        $asgTotal = (int) $this->db->value('SELECT COUNT(*) FROM assignments t WHERE ' . AcademicService::visible('t'), [$uid]);
        $asgDone = (int) $this->db->value("SELECT COUNT(*) FROM assignment_user_states s JOIN assignments t ON t.id = s.assignment_id WHERE s.user_id = ? AND s.status = 'completed' AND " . AcademicService::visible('t'), [$uid, $uid]);
        $asgDoneWin = (int) $this->db->value("SELECT COUNT(*) FROM assignment_user_states WHERE user_id = ? AND status = 'completed' AND completed_at > ?", [$uid, $since]);
        $planned = $q("SELECT COUNT(*) AS n, COALESCE(SUM(status = 'completed'), 0) AS done FROM tasks WHERE user_id = ? AND status <> 'cancelled' AND due_at > ? AND due_at <= ?", [$uid, $since, $now]);
        $tasks = $q("SELECT COUNT(*) AS created, COALESCE(SUM(status = 'completed' AND completed_at > ?), 0) AS completed FROM tasks WHERE user_id = ? AND created_at > ?", [$since, $uid, $since]);
        $open = $q("SELECT COUNT(*) AS n, COALESCE(SUM(due_at IS NOT NULL AND due_at < ?), 0) AS overdue FROM tasks WHERE user_id = ? AND status IN ('pending','in_progress')", [$now, $uid]);
        $focus = $q("SELECT COUNT(*) AS n, COALESCE(FLOOR(SUM(focus_seconds) / 60), 0) AS minutes FROM focus_sessions WHERE user_id = ? AND status = 'completed' AND timer_type NOT IN ('short_break','long_break') AND ended_at > ?", [$uid, $since]);
        $ended = $q("SELECT COALESCE(SUM(status = 'interrupted'), 0) AS interrupted, COALESCE(SUM(status = 'cancelled'), 0) AS cancelled FROM focus_sessions WHERE user_id = ? AND ended_at > ?", [$uid, $since]);
        $xpWin = (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM xp_events WHERE user_id = ? AND created_at > ?', [$uid, $since]);
        $in = implode(',', array_fill(0, count(self::RECENT), '?'));
        $recent = $this->db->all("SELECT event_name, entity_type, entity_id, occurred_at FROM analytics_events WHERE user_id = ? AND event_name IN ($in) ORDER BY occurred_at DESC, id LIMIT 10", [$uid, ...self::RECENT]);
        $avg = static fn(array $r): ?float => $r['avg'] === null ? null : (float) $r['avg'];
        return [
            'windowDays' => $days, 'since' => Clock::iso($since),
            'quizzes' => ['attempts' => (int) $cur['n'], 'distinctQuizzes' => (int) $cur['quizzes'], 'averagePercentage' => $avg($cur), 'bestPercentage' => $cur['best'] === null ? null : (float) $cur['best'], 'previousAveragePercentage' => $avg($prev), 'previousAttempts' => (int) $prev['n']],
            'assignments' => ['completedInWindow' => $asgDoneWin, 'completed' => $asgDone, 'visible' => $asgTotal],
            'tasks' => ['createdInWindow' => (int) $tasks['created'], 'completedInWindow' => (int) $tasks['completed'], 'plannedInWindow' => (int) $planned['n'], 'plannedCompleted' => (int) $planned['done'], 'open' => (int) $open['n'], 'overdue' => (int) $open['overdue']],
            'focus' => ['sessionsCompleted' => (int) $focus['n'], 'minutes' => (int) $focus['minutes'], 'interrupted' => (int) $ended['interrupted'], 'cancelled' => (int) $ended['cancelled']],
            'gamification' => $this->gam->profile($uid) + ['xpInWindow' => $xpWin],
            'recentActivity' => array_map(static fn(array $e): array => ['event' => $e['event_name'], 'entityType' => $e['entity_type'], 'entityId' => $e['entity_id'], 'at' => Clock::iso($e['occurred_at'])], $recent),
        ];
    }
}
