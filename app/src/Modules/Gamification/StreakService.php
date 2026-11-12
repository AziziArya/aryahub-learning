<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Modules\Analytics\EventRecorder;

/**
 * A streak day is a calendar day (in the student's own timezone) with at least one QUALIFYING event: a quiz submitted,
 * an assignment completed, a task completed or a focus session completed. Derived from the event history on demand;
 * `user_streaks` is only a cache. Logging in or opening pages never counts.
 */
final class StreakService
{
    public const QUALIFYING = ['quiz_submitted', 'assignment_completed', 'task_completed', 'focus_completed'];

    public function __construct(private readonly Database $db, private readonly EventRecorder $events) {}

    /** @return array{current: int, longest: int, activeToday: bool} */
    public function compute(string $userId): array
    {
        $tzName = (string) ($this->db->value('SELECT timezone FROM user_preferences WHERE user_id = ?', [$userId]) ?? 'UTC');
        try { $tz = new \DateTimeZone($tzName); } catch (\Exception) { $tz = new \DateTimeZone('UTC'); }
        $utc = new \DateTimeZone('UTC');
        $in = implode(',', array_fill(0, count(self::QUALIFYING), '?'));
        $days = [];
        foreach ($this->db->all("SELECT occurred_at FROM analytics_events WHERE user_id = ? AND event_name IN ($in) AND occurred_at >= ?", [$userId, ...self::QUALIFYING, Clock::plus('-400 days')]) as $r) {
            $days[(new \DateTimeImmutable($r['occurred_at'], $utc))->setTimezone($tz)->format('Y-m-d')] = true;
        }
        $today = Clock::now()->setTimezone($tz)->setTime(0, 0);
        $d = $today;
        if (!isset($days[$d->format('Y-m-d')])) { $d = $d->modify('-1 day'); }
        $current = 0;
        while (isset($days[$d->format('Y-m-d')])) { $current++; $d = $d->modify('-1 day'); }
        $longest = 0; $run = 0; $prev = null;
        $keys = array_keys($days); sort($keys);
        foreach ($keys as $k) {
            $run = ($prev !== null && (new \DateTimeImmutable($prev, $tz))->modify('+1 day')->format('Y-m-d') === $k) ? $run + 1 : 1;
            $longest = max($longest, $run); $prev = $k;
        }
        return ['current' => $current, 'longest' => max($longest, $current), 'activeToday' => isset($days[$today->format('Y-m-d')])];
    }

    /** Recomputes, updates the cache and records `streak_updated` when it changed. @return array{current: int, longest: int, activeToday: bool} */
    public function refresh(string $userId): array
    {
        $s = $this->compute($userId);
        $cached = $this->db->one('SELECT current_streak, longest_streak FROM user_streaks WHERE user_id = ?', [$userId]);
        if ($cached === null || (int) $cached['current_streak'] !== $s['current'] || (int) $cached['longest_streak'] !== $s['longest']) {
            $this->db->exec('INSERT INTO user_streaks (user_id, current_streak, longest_streak, last_activity_date, updated_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE current_streak = VALUES(current_streak), longest_streak = VALUES(longest_streak), last_activity_date = VALUES(last_activity_date), updated_at = VALUES(updated_at)',
                [$userId, $s['current'], $s['longest'], Clock::now()->format('Y-m-d'), Clock::db()]);
            $this->events->record($userId, 'streak_updated', null, null, null, ['current' => $s['current'], 'longest' => $s['longest']], 'streak_updated:' . $userId . ':' . Clock::now()->format('Y-m-d') . ':' . $s['current']);
        }
        return $s;
    }
}
