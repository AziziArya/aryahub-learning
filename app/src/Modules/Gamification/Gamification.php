<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

use AryaHub\Database\Database;
use AryaHub\Modules\Analytics\EventRecorder;

/**
 * Orchestrator: every reward decision is made here, on the server, from data it reads itself. Callers pass identifiers of things that
 * already happened (a submitted attempt, a completed task); no amount ever comes from a request. All rewards are idempotent.
 */
final class Gamification
{
    public function __construct(
        private readonly Database $db, private readonly EventRecorder $events, public readonly XpService $xp, public readonly XpRules $rules,
        public readonly BadgeService $badges, public readonly StreakService $streaks, public readonly ChallengeService $challenges,
    ) {}

    /** Re-derives streak, challenge progress and badges after something rewardable happened. */
    public function afterActivity(string $userId): void
    {
        $this->streaks->refresh($userId);
        $this->challenges->refresh($userId);
        $this->badges->evaluate($userId);
    }

    /** Registered as an AttemptService submit listener (runs inside the submit transaction, exactly once per attempt). @param array<string, mixed> $attempt @param array<string, mixed> $result */
    public function onQuizSubmitted(array $attempt, array $result, string $quizId): void
    {
        $uid = (string) $attempt['user_id'];
        // an administrator's attempt left open from before (timed out by cron) pays nobody, the quiz's creator included
        if ($this->db->value("SELECT 1 FROM users WHERE id = ? AND role = 'admin'", [$uid]) !== null) { return; }
        $answered = (int) $result['correct'] + (int) $result['incorrect'];
        $quiz = $this->db->one('SELECT quiz_type, created_by FROM quizzes WHERE id = ?', [$quizId]);
        if ($quiz === null) { return; }
        if ($quiz['quiz_type'] === 'community') {
            $this->events->record($uid, 'community_quiz_attempted', null, 'quiz', $quizId, ['attemptId' => $attempt['id']], 'community_quiz_attempted:' . $attempt['id']);
        }
        if ($answered > 0 && $quiz['created_by'] !== $uid) {   // empty submits and your own quizzes never pay
            $pct = (float) $result['percentage'];
            $prior = $this->db->one("SELECT COUNT(*) AS c, MAX(a.percentage) AS best FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = ? AND a.user_id = ? AND a.status = 'submitted' AND a.id <> ? AND a.correct_count + a.incorrect_count > 0", [$quizId, $uid, $attempt['id']]);
            $first = (int) $prior['c'] === 0;
            $amount = $first ? $this->rules->get('quiz_first_base') + intdiv((int) $pct, 10) : intdiv((int) floor($pct - (float) $prior['best']), max(1, $this->rules->get('quiz_improvement_step')));
            $this->xp->award($uid, $amount, 'quiz', $quizId, $first ? 'quiz_completed' : 'quiz_improved', 'quiz_completed:' . $attempt['id'], $this->rules->get('quiz_daily_cap'));
            $total = $answered + (int) $result['unanswered'];
            if ($first && $quiz['quiz_type'] === 'community' && $answered * 2 >= $total) {   // a real attempt by a different student
                $this->xp->award((string) $quiz['created_by'], $this->rules->get('creator_completion'), 'creator', $quizId, 'creator_completion', 'creator_completion:' . $quizId . ':' . $uid, $this->rules->get('creator_daily_cap'));
            }
        }
        $this->afterActivity($uid);
    }

    public function onAssignmentCompleted(string $userId, string $assignmentId): void
    {
        $this->xp->award($userId, $this->rules->get('assignment_completed'), 'assignment', $assignmentId, 'assignment_completed', 'assignment_completed:' . $userId . ':' . $assignmentId, $this->rules->get('assignment_daily_cap'));
        $this->afterActivity($userId);
    }

    public function onTaskCompleted(string $userId, string $taskId): void
    {
        $this->xp->award($userId, $this->rules->get('task_completed'), 'task', $taskId, 'task_completed', 'task_completed:' . $taskId, $this->rules->get('task_daily_cap'));   // first completion only
        $this->afterActivity($userId);
    }

    /** @param array<string, mixed> $session a completed focus session row */
    public function onFocusCompleted(string $userId, array $session): void
    {
        $secs = (int) $session['focus_seconds'];
        if (!in_array($session['timer_type'], ['short_break', 'long_break'], true) && $secs >= $this->rules->get('focus_min_seconds')) {
            $amount = min($this->rules->get('focus_max_per_session'), intdiv($secs, 300) * $this->rules->get('focus_per_5min'));
            $this->xp->award($userId, $amount, 'focus', (string) $session['id'], 'focus_completed', 'focus_completed:' . $session['id'], $this->rules->get('focus_daily_cap'));
        }
        $this->afterActivity($userId);
    }

    public function onQuizApproved(string $creatorId, string $quizId): void
    {
        $this->xp->award($creatorId, $this->rules->get('creator_approved'), 'creator', $quizId, 'creator_approved', 'creator_approved:' . $quizId, $this->rules->get('creator_daily_cap'));
        $this->afterActivity($creatorId);
    }

    public function onRated(string $creatorId, string $raterId, string $quizId, int $rating): void
    {
        if ($rating >= 4 && $creatorId !== $raterId) {
            $this->xp->award($creatorId, $this->rules->get('creator_rating'), 'creator', $quizId, 'creator_rating', 'creator_rating:' . $quizId . ':' . $raterId, $this->rules->get('creator_daily_cap'));
        }
    }

    /** @return array<string, mixed> */
    public function profile(string $userId): array
    {
        $xp = $this->xp->total($userId); $level = XpRules::level($xp);
        return ['xp' => $xp, 'level' => $level, 'levelStartsAt' => XpRules::floorOf($level), 'nextLevelAt' => XpRules::floorOf($level + 1), 'streak' => $this->streaks->compute($userId), 'badgesEarned' => $this->badges->count($userId)];
    }
}
