<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Audit\AuditLog;
use AryaHub\Modules\Quiz\AnswerHistory;
use AryaHub\Modules\Auth\PersonName;
use AryaHub\Modules\Feedback\SuggestionController;

/**
 * Complete deletion of a student account, in one transaction.
 *
 * Removed: everything that is only about the account (preferences, devices, sessions, reset tokens, tasks, notes, goals, focus sessions,
 * streaks, assignment states, group memberships), its quiz attempts with answers and answer history, ratings, reports and feedback it
 * wrote, XP, badges, challenge progress, analytics events, security events, and the quizzes it made that nobody else ever saw.
 * Archived: a quiz that was published (or that others have touched) stays, because other students' attempts and results depend on it;
 * community quizzes are archived so nobody can start them again.
 * What stays points at the account through created_by (published quizzes and their frozen versions, official content of a former admin).
 * In that case the account row is anonymised in place (DeletedAccount: name "حساب حذف‌شده", unique reserved e-mail, unusable password,
 * disabled, new analytics id); otherwise the row is deleted. No frozen quiz version is ever updated, so the immutability triggers stay.
 * Kept: audit_log rows (internal ids and times only, never a name or an e-mail). The entry user.deleted holds the internal id and counts.
 */
final class UserDeletion
{
    private readonly AnswerHistory $history;

    public function __construct(private readonly Database $db, private readonly AuditLog $audit, ?AnswerHistory $history = null)
    {
        $this->history = $history ?? new AnswerHistory($db);
    }

    /**
     * Which of the account's quizzes disappear with it and which are handed over. A quiz is removed only when it was never
     * published and nobody else attempted, rated, reported, linked or opened it.
     * @return array{delete: list<string>, keep: list<string>}
     */
    public function classifyQuizzes(string $userId): array
    {
        $rows = $this->db->all(
            "SELECT z.id, z.status, z.published_at,
                    (SELECT COUNT(*) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = z.id AND a.user_id <> ?)
                  + (SELECT COUNT(*) FROM assignment_quizzes WHERE quiz_id = z.id) + (SELECT COUNT(*) FROM exam_quizzes WHERE quiz_id = z.id) + (SELECT COUNT(*) FROM resource_quizzes WHERE quiz_id = z.id)
                  + (SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = z.id AND user_id <> ?) + (SELECT COUNT(*) FROM quiz_reports WHERE quiz_id = z.id AND reporter_user_id <> ?)
                  + (SELECT COUNT(*) FROM focus_sessions WHERE quiz_id = z.id AND user_id <> ?) AS others
               FROM quizzes z WHERE z.created_by = ? ORDER BY z.id", [$userId, $userId, $userId, $userId, $userId]);
        $out = ['delete' => [], 'keep' => []];
        foreach ($rows as $z) {
            $neverShown = $z['published_at'] === null && in_array($z['status'], ['draft', 'pending_review', 'rejected'], true);
            $out[$neverShown && (int) $z['others'] === 0 ? 'delete' : 'keep'][] = $z['id'];
        }
        return $out;
    }

    /** @throws HttpException 404 unknown or already deleted, 403 self, 409 not a student, 400 e-mail confirmation does not match */
    public function delete(Principal $actor, string $id, string $confirmEmail): void
    {
        $u = $this->db->one('SELECT email, role FROM users WHERE id = ? AND ' . DeletedAccount::notDeleted(), [$id]);
        if ($u === null) { throw HttpException::notFound('User not found.'); }
        if ($id === $actor->userId) { throw new HttpException(403, 'CANNOT_DELETE_SELF', 'You cannot delete your own account.'); }
        if ($u['role'] !== 'student') { throw HttpException::conflict('USER_NOT_STUDENT', 'Change the role to student before deleting this account.'); }
        if (mb_strtolower(trim($confirmEmail)) !== mb_strtolower($u['email'])) {
            throw HttpException::badRequest('EMAIL_CONFIRMATION_MISMATCH', 'Type the e-mail address of the account to confirm the deletion.');
        }

        $this->erase($actor->userId, $id);
    }

    /** A student deletes their own account with their password. @throws HttpException 409 not a student, 400 unconfirmed, 403 wrong password */
    public function deleteSelf(Principal $me, string $password, bool $confirm): void
    {
        $u = $this->db->one('SELECT role, password_hash FROM users WHERE id = ?', [$me->userId]) ?? throw HttpException::notFound('User not found.');
        if ($u['role'] !== 'student') { throw HttpException::conflict('USER_NOT_STUDENT', 'The administrator account cannot be deleted here.'); }
        if (!$confirm) { throw HttpException::badRequest('CONFIRMATION_REQUIRED', 'Confirm the deletion.'); }
        if (!(new \AryaHub\Security\Passwords())->verify($password, $u['password_hash'])) { throw new HttpException(403, 'WRONG_PASSWORD', 'The password is not correct.'); }
        $this->erase($me->userId, $me->userId);
    }

    private function erase(string $actorId, string $id): void
    {
        $this->db->transaction(function () use ($actorId, $id): void {
            $locked = $this->db->one('SELECT role FROM users WHERE id = ? FOR UPDATE', [$id]);
            if ($locked === null) { throw HttpException::notFound('User not found.'); }
            if ($locked['role'] !== 'student') { throw HttpException::conflict('USER_NOT_STUDENT', 'Change the role to student before deleting this account.'); }
            $now = Clock::db();

            // What the account did as a student.
            $mine = '(SELECT id FROM quiz_attempts WHERE user_id = ?)';
            // answer_saves exists only after migration 010; before it is listed the table is not touched (nothing was ever recorded in it).
            if ($this->history->enabled()) { $this->db->exec("DELETE FROM answer_saves WHERE attempt_id IN $mine", [$id]); }
            $this->db->exec("DELETE FROM quiz_answers WHERE attempt_id IN $mine", [$id]);
            foreach (['quiz_attempts' => 'user_id', 'quiz_ratings' => 'user_id', 'quiz_reports' => 'reporter_user_id', 'feedback' => 'user_id', 'xp_events' => 'user_id',
                      'user_badges' => 'user_id', 'challenge_participations' => 'user_id', 'analytics_events' => 'user_id', 'security_events' => 'user_id',
                      'focus_sessions' => 'user_id'] as $table => $column) {
                $this->db->exec("DELETE FROM $table WHERE $column = ?", [$id]);   // security_events: the foreign key would only blank user_id
            }

            // Suggestions (migration 011): what the account wrote goes; reviews by a former admin lose the reviewer. Not touched before 011.
            if (SuggestionController::available($this->db)) {
                $this->db->exec('DELETE FROM content_suggestions WHERE user_id = ?', [$id]);
                $this->db->exec('UPDATE content_suggestions SET reviewed_by = NULL WHERE reviewed_by = ?', [$id]);
            }

            // What the account made: never shown quizzes go, the rest stays (created_by is not touched) and is archived when it is a community quiz.
            $quizzes = $this->classifyQuizzes($id);
            foreach ($quizzes['delete'] as $qid) {
                $this->db->exec('UPDATE quizzes SET current_version_id = NULL WHERE id = ?', [$qid]);
                $this->db->exec('DELETE o FROM question_options o JOIN questions q ON q.id = o.question_id JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE v.quiz_id = ?', [$qid]);
                $this->db->exec('DELETE q FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE v.quiz_id = ?', [$qid]);
                $this->db->exec('DELETE FROM quiz_versions WHERE quiz_id = ?', [$qid]);
                $this->db->exec('DELETE FROM quizzes WHERE id = ?', [$qid]);
            }
            foreach ($quizzes['keep'] as $qid) {
                $this->db->exec("UPDATE quizzes SET reviewed_by = NULL, pending_review_version = NULL,
                        status = IF(quiz_type = 'community', 'archived', status), archived_at = IF(quiz_type = 'community', COALESCE(archived_at, ?), archived_at), updated_at = ? WHERE id = ?",
                    [$now, $now, $qid]);
            }
            foreach (['quizzes', 'quiz_reports', 'feedback'] as $table) {
                $this->db->exec("UPDATE $table SET reviewed_by = NULL WHERE reviewed_by = ?", [$id]);   // reviewer references of a former admin
            }

            // Is anything left that points at the account (RESTRICT foreign keys)? Then the row stays, anonymised; otherwise it goes.
            $kept = 0;
            foreach (['quizzes', 'quiz_versions', 'assignments', 'exams', 'resources', 'challenges'] as $table) {
                $kept += (int) $this->db->value("SELECT COUNT(*) FROM $table WHERE created_by = ?", [$id]);
            }
            if ($kept === 0) {
                // The foreign keys cascade to preferences, memberships, devices and sessions, reset tokens, tasks, notes, goals, streaks, assignment states.
                $this->db->exec("DELETE FROM users WHERE id = ? AND role = 'student'", [$id]);
            } else {
                foreach (['sessions', 'devices', 'user_preferences', 'group_memberships', 'password_reset_tokens', 'assignment_user_states', 'tasks', 'notes', 'goals', 'user_streaks'] as $table) {
                    $this->db->exec("DELETE FROM $table WHERE user_id = ?", [$id]);
                }
                (new \AryaHub\Modules\Auth\TemporaryPasswords($this->db))->clear($id);
                if ($this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', ['015_planner.sql']) !== null) {
                    foreach (['task_plans', 'planner_prefs', 'planner_templates'] as $table) { $this->db->exec("DELETE FROM $table WHERE user_id = ?", [$id]); }
                }
                if ($this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', ['016_study_groups.sql']) !== null) {
                    $this->db->exec('DELETE FROM study_groups WHERE owner_id = ?', [$id]);
                    $this->db->exec('DELETE FROM study_group_members WHERE user_id = ?', [$id]);
                }
                // The mistake notebook (migration 014); the row stays, so the cascade does not run.
                if ($this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', ['014_review.sql']) !== null) {
                    foreach (['review_items', 'review_prefs'] as $table) { $this->db->exec("DELETE FROM $table WHERE user_id = ?", [$id]); }
                }
                $this->db->exec("UPDATE users SET email = ?, password_hash = ?, display_name = ?, avatar_ref = NULL, account_status = 'disabled', analytics_id = ?, last_login_at = NULL, updated_at = ? WHERE id = ? AND role = 'student'",
                    [DeletedAccount::emailFor($id), DeletedAccount::PASSWORD_HASH, PersonName::DELETED, Ids::uuidv7(), $now, $id]);
            }
            // Self-deletion: the actor may no longer exist, so the row names no actor and says it was the person's own request.
            $this->audit->audit($actorId === $id ? null : $actorId, 'user.deleted', 'user', $id, ['quizzesDeleted' => count($quizzes['delete']), 'quizzesArchived' => count($quizzes['keep'])] + ($actorId === $id ? ['self' => true] : []));
        });
    }
}
