<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Audit\AuditLog;
use AryaHub\Modules\Auth\PersonName;

/**
 * Complete deletion of a student account, in one transaction.
 *
 * Removed: the account and everything that is only about it (preferences, devices, sessions, reset tokens, tasks, notes, goals,
 * focus sessions, streaks, assignment states, group memberships), its quiz attempts with answers and answer history, ratings,
 * reports and feedback it wrote, XP, badges, challenge progress, analytics events, security events, and the quizzes it made that
 * nobody else ever saw (drafts, pending review, rejected).
 * Handed over: a quiz that was published (or that others have touched) goes to the placeholder account "حساب حذف‌شده" and is
 * archived, because other students' attempts and results depend on it. Admin-made content of a former admin (assignments, exams,
 * resources, challenges) goes to the placeholder as well; reviewer references are cleared.
 * Kept: audit_log rows (internal ids and times only, never a name or an e-mail; actor_user_id becomes NULL by its foreign key).
 * The audit entry user.deleted holds the internal id and counts, nothing else.
 */
final class UserDeletion
{
    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    /** The placeholder account's id: the existing one, or a new one on first use. Call inside the deletion transaction. */
    private function placeholderId(): string
    {
        $id = $this->db->value('SELECT id FROM users WHERE email = ?', [DeletedAccount::EMAIL]);
        if ($id !== null) { return (string) $id; }
        $id = Ids::uuidv7();
        $now = Clock::db();
        $this->db->exec("INSERT INTO users (id, analytics_id, email, password_hash, display_name, role, account_status, created_at, updated_at) VALUES (?,?,?,?,?,'student','disabled',?,?)",
            [$id, Ids::uuidv7(), DeletedAccount::EMAIL, DeletedAccount::PASSWORD_HASH, PersonName::DELETED, $now, $now]);
        $this->db->exec('INSERT INTO user_preferences (user_id, updated_at) VALUES (?,?)', [$id, $now]);
        return $id;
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

    /** @throws HttpException 404 unknown or the placeholder, 403 self, 409 not a student, 400 e-mail confirmation does not match */
    public function delete(Principal $actor, string $id, string $confirmEmail): void
    {
        $u = $this->db->one('SELECT email, role FROM users WHERE id = ?', [$id]);
        if ($u === null || $u['email'] === DeletedAccount::EMAIL) { throw HttpException::notFound('User not found.'); }
        if ($id === $actor->userId) { throw new HttpException(403, 'CANNOT_DELETE_SELF', 'You cannot delete your own account.'); }
        if ($u['role'] !== 'student') { throw HttpException::conflict('USER_NOT_STUDENT', 'Change the role to student before deleting this account.'); }
        if (mb_strtolower(trim($confirmEmail)) !== mb_strtolower($u['email'])) {
            throw HttpException::badRequest('EMAIL_CONFIRMATION_MISMATCH', 'Type the e-mail address of the account to confirm the deletion.');
        }

        $this->db->transaction(function () use ($actor, $id): void {
            $locked = $this->db->one('SELECT role FROM users WHERE id = ? FOR UPDATE', [$id]);
            if ($locked === null) { throw HttpException::notFound('User not found.'); }
            if ($locked['role'] !== 'student') { throw HttpException::conflict('USER_NOT_STUDENT', 'Change the role to student before deleting this account.'); }
            $now = Clock::db();
            // The placeholder account is created the first time something has to be handed over, never for a plain deletion.
            $placeholder = null;
            $handOver = function () use (&$placeholder): string { return $placeholder ??= $this->placeholderId(); };

            // What the account did as a student.
            $mine = '(SELECT id FROM quiz_attempts WHERE user_id = ?)';
            $this->db->exec("DELETE FROM answer_saves WHERE attempt_id IN $mine", [$id]);
            $this->db->exec("DELETE FROM quiz_answers WHERE attempt_id IN $mine", [$id]);
            foreach (['quiz_attempts' => 'user_id', 'quiz_ratings' => 'user_id', 'quiz_reports' => 'reporter_user_id', 'feedback' => 'user_id', 'xp_events' => 'user_id',
                      'user_badges' => 'user_id', 'challenge_participations' => 'user_id', 'analytics_events' => 'user_id', 'security_events' => 'user_id',
                      'focus_sessions' => 'user_id'] as $table => $column) {
                $this->db->exec("DELETE FROM $table WHERE $column = ?", [$id]);   // security_events: the foreign key would only blank user_id
            }

            // What the account made.
            $quizzes = $this->classifyQuizzes($id);
            foreach ($quizzes['delete'] as $qid) {
                $this->db->exec('UPDATE quizzes SET current_version_id = NULL WHERE id = ?', [$qid]);
                $this->db->exec('DELETE o FROM question_options o JOIN questions q ON q.id = o.question_id JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE v.quiz_id = ?', [$qid]);
                $this->db->exec('DELETE q FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE v.quiz_id = ?', [$qid]);
                $this->db->exec('DELETE FROM quiz_versions WHERE quiz_id = ?', [$qid]);
                $this->db->exec('DELETE FROM quizzes WHERE id = ?', [$qid]);
            }
            foreach ($quizzes['keep'] as $qid) {
                $this->db->exec("UPDATE quizzes SET created_by = ?, reviewed_by = NULL, pending_review_version = NULL,
                        status = IF(quiz_type = 'community', 'archived', status), archived_at = IF(quiz_type = 'community', COALESCE(archived_at, ?), archived_at), updated_at = ? WHERE id = ?",
                    [$handOver(), $now, $now, $qid]);
            }
            // Leftovers of a former admin: versions, official content, reviewer references.
            foreach (['quiz_versions', 'assignments', 'exams', 'resources', 'challenges'] as $table) {
                if ((int) $this->db->value("SELECT COUNT(*) FROM $table WHERE created_by = ?", [$id]) > 0) {
                    $this->db->exec("UPDATE $table SET created_by = ? WHERE created_by = ?", [$handOver(), $id]);
                }
            }
            foreach (['quizzes', 'quiz_reports', 'feedback'] as $table) {
                $this->db->exec("UPDATE $table SET reviewed_by = NULL WHERE reviewed_by = ?", [$id]);
            }

            // The account itself: the foreign keys cascade to preferences, memberships, devices and sessions, reset tokens, tasks, notes, goals, streaks, assignment states.
            $this->db->exec("DELETE FROM users WHERE id = ? AND role = 'student'", [$id]);
            $this->audit->audit($actor->userId, 'user.deleted', 'user', $id, ['quizzesDeleted' => count($quizzes['delete']), 'quizzesArchived' => count($quizzes['keep'])]);
        });
    }
}
