<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;

/**
 * What the site holds about the signed-in person. Every query is bound to their own id. Columns are listed by hand, so a password
 * hash, token hash or device identifier can never slip into an export.
 */
final class MyData
{
    /** category => [table, query (one ? = user id), migration the table needs or null] */
    private const SETS = [
        'account' => ['users', 'SELECT email, display_name, role, account_status, analytics_id, created_at, last_login_at FROM users WHERE id = ?', null],
        'preferences' => ['user_preferences', 'SELECT language, timezone, show_on_leaderboard, updated_at FROM user_preferences WHERE user_id = ?', null],
        'devices' => ['devices', 'SELECT device_type, browser_family, operating_system, status, first_seen_at, last_seen_at FROM devices WHERE user_id = ?', null],
        'signIns' => ['sessions', 'SELECT created_at, last_seen_at, expires_at, revoked_at FROM sessions WHERE user_id = ?', null],
        'securityEvents' => ['security_events', 'SELECT event_type, created_at FROM security_events WHERE user_id = ?', null],
        'quizAttempts' => ['quiz_attempts', 'SELECT a.id, z.title AS quiz, a.status, a.started_at, a.submitted_at, a.score, a.percentage, a.duration_seconds FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id WHERE a.user_id = ?', null],
        'quizAnswers' => ['quiz_answers', 'SELECT n.attempt_id, q.prompt, n.answer_value, o.option_text AS chosen_option, n.is_correct, n.answered_at FROM quiz_answers n JOIN quiz_attempts a ON a.id = n.attempt_id JOIN questions q ON q.id = n.question_id LEFT JOIN question_options o ON o.id = n.selected_option_id WHERE a.user_id = ?', null],
        'quizzesIMade' => ['quizzes', 'SELECT title, status, visibility, created_at FROM quizzes WHERE created_by = ?', null],
        'ratings' => ['quiz_ratings', 'SELECT quiz_id, rating, feedback, created_at FROM quiz_ratings WHERE user_id = ?', null],
        'reports' => ['quiz_reports', 'SELECT quiz_id, reason, description, status, created_at FROM quiz_reports WHERE reporter_user_id = ?', null],
        'tasks' => ['tasks', 'SELECT id, title, description, status, priority, due_at, completed_at, created_at FROM tasks WHERE user_id = ?', null],
        'notes' => ['notes', 'SELECT title, content, created_at, updated_at, archived_at FROM notes WHERE user_id = ?', null],
        'goals' => ['goals', 'SELECT title, description, target_value, current_value, unit, status, start_at, end_at, created_at FROM goals WHERE user_id = ?', null],
        'focusSessions' => ['focus_sessions', 'SELECT timer_type, status, planned_seconds, focus_seconds, started_at, ended_at, task_id FROM focus_sessions WHERE user_id = ?', null],
        'assignments' => ['assignment_user_states', 'SELECT assignment_id, status, started_at, completed_at FROM assignment_user_states WHERE user_id = ?', null],
        'points' => ['xp_events', 'SELECT amount, reason, source_type, created_at FROM xp_events WHERE user_id = ?', null],
        'badges' => ['user_badges', 'SELECT b.name, u.awarded_at FROM user_badges u JOIN badges b ON b.id = u.badge_id WHERE u.user_id = ?', null],
        'challenges' => ['challenge_participations', 'SELECT challenge_id, progress, status, started_at FROM challenge_participations WHERE user_id = ?', null],
        'activityEvents' => ['analytics_events', 'SELECT event_name, occurred_at, entity_type, entity_id, metadata FROM analytics_events WHERE user_id = ?', null],
        'feedback' => ['feedback', 'SELECT category, title, message, status, created_at FROM feedback WHERE user_id = ?', null],
        'suggestions' => ['content_suggestions', 'SELECT target_type, kind, message, status, admin_note, created_at FROM content_suggestions WHERE user_id = ?', '011_content_suggestions.sql'],
        'taskPlans' => ['task_plans', 'SELECT task_id, planned_date, estimate_minutes, block_start, block_end, checklist, important, repeat_rule FROM task_plans WHERE user_id = ?', '015_planner.sql'],
        'plannerTemplates' => ['planner_templates', 'SELECT name, items, created_at FROM planner_templates WHERE user_id = ?', '015_planner.sql'],
        'reviewNotebook' => ['review_items', 'SELECT question_id, source, box, lapses, due_at, created_at, last_reviewed_at FROM review_items WHERE user_id = ?', '014_review.sql'],
        'studySettings' => ['study_prefs', 'SELECT settings, updated_at FROM study_prefs WHERE user_id = ?', '018_study_room.sql'],
        'studyRituals' => ['study_sessions', 'SELECT rhythm, intention, mood, reflection, subject_id, created_at FROM study_sessions WHERE user_id = ?', '018_study_room.sql'],
        'studyMixes' => ['study_mixes', 'SELECT name, levels, updated_at FROM study_mixes WHERE user_id = ?', '019_study_world.sql'],
        'studyPlants' => ['study_plants', 'SELECT species, focus_session_id, created_at FROM study_plants WHERE user_id = ?', '019_study_world.sql'],
        'studyGroups' => ['study_group_members', 'SELECT g.name, m.status, m.joined_at FROM study_group_members m JOIN study_groups g ON g.id = m.group_id WHERE m.user_id = ?', '016_study_groups.sql'],
    ];

    public function __construct(private readonly Database $db) {}

    /** @return array<string, array{0: string, 1: string, 2: ?string}> the sets that exist in this database */
    private function sets(): array
    {
        $applied = array_column($this->db->all('SELECT name FROM schema_migrations'), 'name');
        return array_filter(self::SETS, static function (array $s) use ($applied): bool {
            return $s[2] === null || array_filter($applied, static fn(string $n): bool => $n === $s[2] || str_starts_with($n, substr($s[2], 0, 4))) !== [];
        });
    }

    /** @return array<string, int> */
    public function counts(string $uid): array
    {
        $out = [];
        foreach ($this->sets() as $name => [, $sql]) { $out[$name] = (int) $this->db->value("SELECT COUNT(*) FROM ($sql) x", [$uid]); }
        return $out;
    }

    /** @return array<string, mixed> times are UTC */
    public function export(string $uid): array
    {
        $out = ['generatedAt' => Clock::iso(Clock::db()), 'timesAre' => 'UTC'];
        foreach ($this->sets() as $name => [, $sql]) { $out[$name] = $this->db->all($sql, [$uid]); }
        return $out;
    }
}
