<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Modules\Analytics\EventRecorder;

/**
 * Badge definitions live in the database (`badges`) and are synced from CATALOG, so wording/thresholds can change without code
 * touching earned badges. Criteria are {"metric": ..., "count": N}; each metric is a fixed server-side query (no generic rules engine).
 * Metrics count DISTINCT quizzes / completed objects, so repeating the same trivial action never earns a badge.
 */
final class BadgeService
{
    public const CATALOG = [
        ['first_quiz', 'First steps', 'Complete your first quiz.', 'learning', ['metric' => 'quizzes_submitted', 'count' => 1]],
        ['quiz_5', 'Quiz regular', 'Complete 5 different quizzes.', 'learning', ['metric' => 'quizzes_submitted', 'count' => 5]],
        ['perfect_score', 'Flawless', 'Answer every question of a quiz (3+ questions) correctly.', 'learning', ['metric' => 'perfect_scores', 'count' => 1]],
        ['assignments_3', 'On top of it', 'Complete 3 assignments.', 'learning', ['metric' => 'assignments_completed', 'count' => 3]],
        ['tasks_10', 'Organised', 'Complete 10 personal tasks.', 'consistency', ['metric' => 'tasks_completed', 'count' => 10]],
        ['focus_5', 'Focused', 'Finish 5 focus sessions of at least 5 minutes.', 'consistency', ['metric' => 'focus_sessions', 'count' => 5]],
        ['streak_3', 'Three in a row', 'Reach a 3-day learning streak.', 'consistency', ['metric' => 'streak_days', 'count' => 3]],
        ['streak_7', 'A full week', 'Reach a 7-day learning streak.', 'consistency', ['metric' => 'streak_days', 'count' => 7]],
        ['first_creation', 'Creator', 'Get a quiz you created approved and published.', 'creation', ['metric' => 'quizzes_published', 'count' => 1]],
        ['explorer', 'Explorer', 'Open 5 different resources.', 'exploration', ['metric' => 'distinct_resources_viewed', 'count' => 5]],
        ['challenger', 'Challenger', 'Complete a challenge.', 'challenge', ['metric' => 'challenges_completed', 'count' => 1]],
    ];

    private bool $synced = false;

    public function __construct(private readonly Database $db, private readonly EventRecorder $events, private readonly StreakService $streaks) {}

    public function sync(): void
    {
        if ($this->synced) { return; }
        foreach (self::CATALOG as [$code, $name, $desc, $cat, $criteria]) {
            $this->db->exec("INSERT INTO badges (id, code, name, description, category, criteria, status, created_at) VALUES (?,?,?,?,?,?,'active',?)
                ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), category = VALUES(category), criteria = VALUES(criteria)",
                [Ids::uuidv7(), $code, $name, $desc, $cat, json_encode($criteria, JSON_THROW_ON_ERROR), Clock::db()]);
        }
        $this->synced = true;
    }

    /** @param array<string, int> $cache */
    private function metric(string $m, string $u, array &$cache): int
    {
        if (isset($cache[$m])) { return $cache[$m]; }
        $q = fn(string $sql, array $p = []): int => (int) $this->db->value($sql, [$u, ...$p]);
        return $cache[$m] = match ($m) {
            'quizzes_submitted' => $q("SELECT COUNT(DISTINCT v.quiz_id) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE a.user_id = ? AND a.status = 'submitted' AND a.correct_count + a.incorrect_count > 0"),
            'perfect_scores' => $q("SELECT COUNT(DISTINCT v.quiz_id) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE a.user_id = ? AND a.status = 'submitted' AND a.correct_count >= 3 AND a.incorrect_count = 0 AND a.unanswered_count = 0"),
            'assignments_completed' => $q("SELECT COUNT(*) FROM assignment_user_states WHERE user_id = ? AND status = 'completed'"),
            'tasks_completed' => $q("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND status = 'completed'"),
            'focus_sessions' => $q("SELECT COUNT(*) FROM focus_sessions WHERE user_id = ? AND status = 'completed' AND timer_type NOT IN ('short_break','long_break') AND focus_seconds >= 300"),
            'streak_days' => $this->streaks->compute($u)['longest'],
            'quizzes_published' => $q("SELECT COUNT(*) FROM quizzes WHERE created_by = ? AND quiz_type = 'community' AND visibility = 'public' AND published_at IS NOT NULL"),
            'distinct_resources_viewed' => $q("SELECT COUNT(DISTINCT entity_id) FROM analytics_events WHERE user_id = ? AND event_name = 'resource_viewed'"),
            'challenges_completed' => $q("SELECT COUNT(*) FROM challenge_participations WHERE user_id = ? AND status = 'completed'"),
            default => 0,
        };
    }

    /** Catalog with the caller's earned state and progress. @return list<array<string, mixed>> */
    public function list(string $userId): array
    {
        $this->sync();
        $cache = [];
        return array_map(function (array $b) use ($userId, &$cache): array {
            $c = json_decode((string) $b['criteria'], true) ?: [];
            $have = $b['awarded_at'] !== null ? (int) $c['count'] : min((int) $c['count'], $this->metric((string) $c['metric'], $userId, $cache));
            return ['code' => $b['code'], 'name' => $b['name'], 'description' => $b['description'], 'category' => $b['category'], 'earned' => $b['awarded_at'] !== null,
                    'awardedAt' => Clock::iso($b['awarded_at']), 'progress' => ['current' => $have, 'target' => (int) $c['count']]];
        }, $this->db->all("SELECT b.code, b.name, b.description, b.category, b.criteria, ub.awarded_at FROM badges b LEFT JOIN user_badges ub ON ub.badge_id = b.id AND ub.user_id = ? WHERE b.status = 'active' ORDER BY b.category, b.code", [$userId]));
    }

    /** Awards every badge whose criteria are now met (idempotent: UNIQUE(user, badge)). @return list<string> newly awarded codes */
    public function evaluate(string $userId): array
    {
        $this->sync();
        $cache = []; $new = [];
        $rows = $this->db->all("SELECT b.id, b.code, b.criteria FROM badges b WHERE b.status = 'active' AND NOT EXISTS (SELECT 1 FROM user_badges ub WHERE ub.badge_id = b.id AND ub.user_id = ?)", [$userId]);
        foreach ($rows as $b) {
            $c = json_decode((string) $b['criteria'], true) ?: [];
            if ($this->metric((string) ($c['metric'] ?? ''), $userId, $cache) < (int) ($c['count'] ?? PHP_INT_MAX)) { continue; }
            if ($this->db->exec('INSERT INTO user_badges (id, user_id, badge_id, awarded_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE id = id', [Ids::uuidv7(), $userId, $b['id'], Clock::db()]) === 1) {
                $this->events->record($userId, 'badge_awarded', null, 'badge', $b['code'], [], 'badge_awarded:' . $userId . ':' . $b['code']);
                $new[] = $b['code'];
            }
        }
        return $new;
    }

    /** Catalog with how often each badge was awarded (admin view; no per-student data). @return list<array<string, mixed>> */
    public function adminList(): array
    {
        $this->sync();
        return array_map(static fn(array $b): array => ['code' => $b['code'], 'name' => $b['name'], 'category' => $b['category'], 'criteria' => json_decode((string) $b['criteria'], true), 'status' => $b['status'], 'awarded' => (int) $b['n']],
            $this->db->all('SELECT b.code, b.name, b.category, b.criteria, b.status, (SELECT COUNT(*) FROM user_badges ub WHERE ub.badge_id = b.id) AS n FROM badges b ORDER BY b.category, b.code'));
    }

    public function count(string $userId): int { return (int) $this->db->value('SELECT COUNT(*) FROM user_badges WHERE user_id = ?', [$userId]); }
}
