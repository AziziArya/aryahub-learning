<?php
declare(strict_types=1);

namespace AryaHub\Modules\Analytics;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;

/**
 * Aggregates for the admin overview. Every count covers STUDENTS only (role = 'student'), so the administrator's own activity never
 * inflates the numbers. The window is `days` whole UTC calendar days ending with today: [00:00 of day (today - days + 1), 00:00 tomorrow),
 * and every time comparison is `>= from AND < to` (never BETWEEN).
 *
 * "Active user" = a distinct user with at least one event that is a deliberate action, i.e. any event EXCEPT sign-in/out, rewards
 * the system hands out (badge, xp, streak) and moderator-triggered publication. The daily series counts distinct users per UTC day;
 * the window total is a distinct count over the whole window (not the sum of the days).
 */
final class OverviewService
{
    public const MAX_DAYS = 90;
    public const DEFAULT_DAYS = 7;
    public const NOT_ACTIVITY = ['signup_completed', 'login_completed', 'logout_completed', 'badge_awarded', 'xp_awarded', 'streak_updated', 'community_quiz_published'];

    public function __construct(private readonly Database $db) {}

    /** @return array<string, mixed> */
    public function overview(int $days): array
    {
        $today = Clock::now()->setTime(0, 0);
        $start = $today->modify('-' . ($days - 1) . ' days');
        $from = Clock::db($start); $to = Clock::db($today->modify('+1 day'));
        $w = [$from, $to];
        $in = implode(',', array_fill(0, count(self::NOT_ACTIVITY), '?'));
        $ev = "FROM analytics_events e JOIN users u ON u.id = e.user_id WHERE u.role = 'student' AND e.occurred_at >= ? AND e.occurred_at < ?";
        $n = fn(string $sql, array $p): int => (int) $this->db->value($sql, $p);

        $perDay = [];
        foreach ($this->db->all("SELECT DATE(e.occurred_at) AS d, COUNT(DISTINCT e.user_id) AS n $ev AND e.event_name NOT IN ($in) GROUP BY DATE(e.occurred_at)", [...$w, ...self::NOT_ACTIVITY]) as $r) { $perDay[(string) $r['d']] = (int) $r['n']; }
        $daily = [];
        for ($i = 0; $i < $days; $i++) { $d = $start->modify("+$i days")->format('Y-m-d'); $daily[] = ['date' => $d, 'activeUsers' => $perDay[$d] ?? 0]; }

        $events = array_map(static fn(array $r): array => ['event' => $r['name'], 'count' => (int) $r['n']],
            $this->db->all("SELECT e.event_name AS name, COUNT(*) AS n $ev GROUP BY e.event_name ORDER BY n DESC, e.event_name ASC", $w));

        $qa = "FROM quiz_attempts a JOIN users u ON u.id = a.user_id WHERE u.role = 'student' AND a.status = 'submitted' AND a.submitted_at >= ? AND a.submitted_at < ?";
        $real = $this->db->one("SELECT COUNT(*) AS n, COUNT(DISTINCT a.user_id) AS users_n, ROUND(AVG(a.percentage), 1) AS avg_pct $qa AND a.correct_count + a.incorrect_count > 0", $w) ?? [];
        $focus = $this->db->one("SELECT COUNT(*) AS n, COALESCE(FLOOR(SUM(f.focus_seconds) / 60), 0) AS minutes FROM focus_sessions f JOIN users u ON u.id = f.user_id
            WHERE u.role = 'student' AND f.status = 'completed' AND f.timer_type NOT IN ('short_break', 'long_break') AND f.ended_at >= ? AND f.ended_at < ?", $w) ?? [];
        $cq = "FROM quizzes z JOIN users u ON u.id = z.created_by WHERE u.role = 'student' AND z.quiz_type = 'community'";

        return [
            'window' => ['from' => Clock::iso($from), 'to' => Clock::iso($to), 'days' => $days],
            'activeUsers' => $n("SELECT COUNT(DISTINCT e.user_id) $ev AND e.event_name NOT IN ($in)", [...$w, ...self::NOT_ACTIVITY]),
            'signedInUsers' => $n("SELECT COUNT(DISTINCT e.user_id) $ev AND e.event_name = 'login_completed'", $w),
            'dailyActiveUsers' => $daily,
            'events' => $events,
            'quizzes' => ['attempts' => (int) ($real['n'] ?? 0), 'distinctUsers' => (int) ($real['users_n'] ?? 0), 'averagePercentage' => ($real['avg_pct'] ?? null) === null ? null : (float) $real['avg_pct'],
                'emptySubmissions' => $n("SELECT COUNT(*) $qa AND a.correct_count + a.incorrect_count = 0", $w)],
            'assignments' => ['completions' => $n("SELECT COUNT(*) $ev AND e.event_name = 'assignment_completed'", $w)],
            'focus' => ['completedSessions' => (int) ($focus['n'] ?? 0), 'minutes' => (int) ($focus['minutes'] ?? 0)],
            'community' => [
                'quizzesCreated' => $n("SELECT COUNT(*) $cq AND z.created_at >= ? AND z.created_at < ?", $w),
                'quizzesPublished' => $n("SELECT COUNT(*) $cq AND z.published_at >= ? AND z.published_at < ?", $w),   // published_at = FIRST publication (COALESCE in QuizService::publish)
                'attempts' => $n("SELECT COUNT(*) $ev AND e.event_name = 'community_quiz_attempted'", $w),
                'reports' => $n("SELECT COUNT(*) FROM quiz_reports r JOIN users u ON u.id = r.reporter_user_id WHERE u.role = 'student' AND r.created_at >= ? AND r.created_at < ?", $w),
                'pendingReview' => $n("SELECT COUNT(*) FROM quizzes z WHERE z.quiz_type = 'community' AND z.pending_review_version IS NOT NULL", []),   // a snapshot of right now, not a window count
            ],
        ];
    }
}
