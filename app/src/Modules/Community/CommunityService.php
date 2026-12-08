<?php
declare(strict_types=1);

namespace AryaHub\Modules\Community;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Core\Settings;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Audit\AuditLog;
use AryaHub\Modules\Auth\PersonName;
use AryaHub\Modules\Gamification\Gamification;
use AryaHub\Modules\Gamification\XpRules;
use AryaHub\Modules\Quiz\QuizSchema;
use AryaHub\Modules\Quiz\QuizService;

/**
 * Student-created quizzes. Workflow: draft (private) -> submit for review -> admin approves (published, public) or rejects (with a note).
 * Nothing a student writes becomes visible to others without a human approval. A published quiz keeps serving its live version while a
 * revision waits in review (`pending_review_version`). Ownership: another student's quiz answers 404, always.
 *
 * A quiz imported from a chatbot is published for its creator at once (visibility private). It becomes public after review, or,
 * only if the administrator chose "direct" in the settings, immediately.
 */
final class CommunityService
{
    /** Anti-spam limits (override in config 'community'). */
    public const LIMITS = ['min_questions' => 3, 'max_active_quizzes' => 25, 'max_pending' => 3, 'min_takers_for_average' => 3];

    /** @var array<string, int> */
    private array $lim;

    /** @param array<string, int> $override */
    public function __construct(private readonly Database $db, private readonly QuizService $quizzes, private readonly EventRecorder $events, private readonly AuditLog $audit, private readonly Gamification $gam, array $override = [])
    {
        $this->lim = array_intersect_key(array_map('intval', $override), self::LIMITS) + self::LIMITS;
    }

    public const SETTING = 'community_publishing';

    public function publishingMode(): string { return (new Settings($this->db))->get(self::SETTING, 'review') === 'direct' ? 'direct' : 'review'; }

    /** @return array{available: bool, mode: string} */
    public function publishingSetting(): array { return ['available' => (new Settings($this->db))->available(), 'mode' => $this->publishingMode()]; }

    public function setPublishingMode(Principal $admin, string $mode): void
    {
        (new Settings($this->db))->set(self::SETTING, $mode);
        $this->audit->audit($admin->userId, 'settings.community_publishing', 'setting', null, ['mode' => $mode]);
    }

    /** @param array<string, mixed> $definition @return array{quizId: string, status: string, access: string, reason: string|null} */
    public function importForStudent(Principal $u, array $definition): array
    {
        $id = $this->create($u, $definition, null, null)['quizId'];
        $this->quizzes->publish($id, $u);   // for the creator only: visibility stays private
        $access = 'private'; $reason = null; $now = Clock::db();
        if (count($definition['questions']) < $this->lim['min_questions']) { $reason = 'TOO_FEW_QUESTIONS'; }
        elseif ($this->publishingMode() === 'direct') {
            $this->db->exec("UPDATE quizzes SET visibility = 'public', published_at = ? WHERE id = ?", [$now, $id]);
            $this->audit->audit($u->userId, 'quiz.published_direct', 'quiz', $id);
            $access = 'public';
        } elseif ((int) $this->db->value('SELECT COUNT(*) FROM quizzes WHERE created_by = ? AND pending_review_version IS NOT NULL', [$u->userId]) >= $this->lim['max_pending']) {
            $reason = 'TOO_MANY_PENDING';
        } else {
            $this->db->exec('UPDATE quizzes SET pending_review_version = 1, updated_at = ? WHERE id = ?', [$now, $id]);
            $access = 'review';
        }
        return ['quizId' => $id, 'status' => 'published', 'access' => $access, 'reason' => $reason];
    }

    /** Takes a community quiz out of everyone's list; its creator keeps it. */
    public function hide(Principal $admin, string $quizId): void
    {
        $this->db->one("SELECT 1 FROM quizzes WHERE id = ? AND quiz_type = 'community'", [$quizId]) ?? throw HttpException::notFound('Quiz not found.');
        $this->db->exec("UPDATE quizzes SET visibility = 'private', pending_review_version = NULL, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?", [$admin->userId, Clock::db(), Clock::db(), $quizId]);
        $this->audit->audit($admin->userId, 'quiz.hidden', 'quiz', $quizId);
    }

    /** @return array<string, mixed> */
    private function own(string $userId, string $quizId, bool $lock = false): array
    {
        return $this->db->one("SELECT * FROM quizzes WHERE id = ? AND created_by = ? AND quiz_type = 'community'" . ($lock ? ' FOR UPDATE' : ''), [$quizId, $userId]) ?? throw HttpException::notFound('Quiz not found.');
    }

    private const STUDENT = "IN (SELECT id FROM users WHERE role = 'student')";
    private const M = "FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = z.id AND a.status = 'submitted' AND a.user_id <> z.created_by AND a.user_id IN (SELECT id FROM users WHERE role = 'student')";

    /** @param array<string, mixed> $z @return array<string, mixed> */
    private function present(array $z): array
    {
        $takers = (int) $z['takers'];
        return ['id' => $z['id'], 'title' => $z['title'], 'status' => $z['status'], 'difficulty' => $z['difficulty'], 'visibility' => $z['visibility'],
            'latestVersion' => (int) $z['latest_version'], 'liveVersion' => $z['live_version'] === null ? null : (int) $z['live_version'],
            'pendingReviewVersion' => $z['pending_review_version'] === null ? null : (int) $z['pending_review_version'], 'reviewNote' => $z['review_note'], 'reviewedAt' => Clock::iso($z['reviewed_at']),
            'canEdit' => $z['pending_review_version'] === null && $z['status'] !== 'archived', 'createdAt' => Clock::iso($z['created_at']), 'updatedAt' => Clock::iso($z['updated_at']),
            // Aggregates only; who took the quiz is never shown, and the average stays hidden until enough students took it to be anonymous.
            'metrics' => ['completions' => (int) $z['completions'], 'uniqueTakers' => $takers, 'averagePercentage' => $takers >= $this->lim['min_takers_for_average'] && $z['avg_pct'] !== null ? (float) $z['avg_pct'] : null,
                'ratingAverage' => $z['rating_avg'] === null ? null : (float) $z['rating_avg'], 'ratingCount' => (int) $z['rating_n']]];
    }

    private function select(): string
    {
        return 'SELECT z.*, (SELECT MAX(version_number) FROM quiz_versions WHERE quiz_id = z.id) AS latest_version, (SELECT version_number FROM quiz_versions WHERE id = z.current_version_id) AS live_version,
                (SELECT COUNT(*) ' . self::M . ') AS completions, (SELECT COUNT(DISTINCT a.user_id) ' . self::M . ') AS takers, (SELECT ROUND(AVG(a.percentage), 1) ' . self::M . ') AS avg_pct,
                (SELECT ROUND(AVG(rating), 1) FROM quiz_ratings WHERE quiz_id = z.id AND user_id ' . self::STUDENT . ') AS rating_avg, (SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = z.id AND user_id ' . self::STUDENT . ') AS rating_n FROM quizzes z ';
    }

    /** @return list<array<string, mixed>> */
    public function list(string $userId): array
    {
        return array_map($this->present(...), $this->db->all($this->select() . "WHERE z.created_by = ? AND z.quiz_type = 'community' ORDER BY z.updated_at DESC, z.id LIMIT 200", [$userId]));
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $quizId): array
    {
        $this->own($userId, $quizId);
        return ['quiz' => $this->present($this->db->one($this->select() . 'WHERE z.id = ?', [$quizId])), 'versions' => $this->quizzes->versions($quizId)];
    }

    /** @return array{quizId: string, versionNumber: int} */
    public function create(Principal $u, mixed $definition, ?string $subjectId, ?string $topicId): array
    {
        if ((int) $this->db->value("SELECT COUNT(*) FROM quizzes WHERE created_by = ? AND quiz_type = 'community' AND status <> 'archived'", [$u->userId]) >= $this->lim['max_active_quizzes']) {
            throw HttpException::conflict('TOO_MANY_QUIZZES', 'You have reached the limit of active quizzes. Archive some first.');
        }
        $res = $this->quizzes->create($u, 'community', $definition, $subjectId, $topicId, 'private');
        $this->events->record($u->userId, 'community_quiz_created', null, 'quiz', $res['quizId']);
        return $res;
    }

    /** @return array{versionNumber: int, createdNewVersion: bool} */
    public function saveDraft(Principal $u, string $quizId, mixed $definition): array
    {
        $q = $this->own($u->userId, $quizId);
        if ($q['pending_review_version'] !== null) { throw HttpException::conflict('IN_REVIEW', 'This quiz is waiting for review. Withdraw it before editing.'); }
        if ($q['status'] === 'archived') { throw HttpException::conflict('ARCHIVED', 'Archived quizzes cannot be edited.'); }
        return $this->quizzes->replaceDraft($quizId, $u, $definition);
    }

    /** @return array<string, mixed> */
    public function submitForReview(Principal $u, string $quizId): array
    {
        $this->db->transaction(function () use ($u, $quizId): void {
            $q = $this->own($u->userId, $quizId, true);
            if ($q['status'] === 'archived') { throw HttpException::conflict('ARCHIVED', 'Archived quizzes cannot be submitted.'); }
            if ($q['pending_review_version'] !== null) { throw HttpException::conflict('ALREADY_PENDING', 'This quiz is already waiting for review.'); }
            $v = $this->db->one('SELECT id, version_number, published_at FROM quiz_versions WHERE quiz_id = ? ORDER BY version_number DESC LIMIT 1', [$quizId]);
            if ($v === null || $v['published_at'] !== null) { throw HttpException::conflict('NOTHING_TO_SUBMIT', 'There is no unpublished draft. Save your changes first.'); }
            if ((int) $this->db->value("SELECT COUNT(*) FROM quizzes WHERE created_by = ? AND pending_review_version IS NOT NULL", [$u->userId]) >= $this->lim['max_pending']) { throw HttpException::conflict('TOO_MANY_PENDING', 'Wait for your other quizzes to be reviewed first.'); }
            $def = $this->quizzes->loadDefinition($v['id']);
            $issues = QuizSchema::validate($def);
            if ($issues !== []) { throw HttpException::validation(array_map(static fn(array $i): array => ['field' => $i['path'], 'message' => $i['message']], $issues)); }
            if (count($def['questions']) < $this->lim['min_questions']) { throw HttpException::validation([['field' => 'questions', 'message' => 'A community quiz needs at least ' . $this->lim['min_questions'] . ' questions.']]); }
            $this->db->exec('UPDATE quizzes SET pending_review_version = ?, review_note = NULL, status = ?, updated_at = ? WHERE id = ?', [(int) $v['version_number'], $q['current_version_id'] === null ? 'pending_review' : $q['status'], Clock::db(), $quizId]);
        });
        return $this->show($u->userId, $quizId);
    }

    public function withdraw(string $userId, string $quizId): void
    {
        $this->db->transaction(function () use ($userId, $quizId): void {
            $q = $this->own($userId, $quizId, true);
            if ($q['pending_review_version'] === null) { throw HttpException::conflict('NOT_PENDING', 'This quiz is not waiting for review.'); }
            $this->db->exec('UPDATE quizzes SET pending_review_version = NULL, status = ?, updated_at = ? WHERE id = ?', [$q['current_version_id'] === null ? 'draft' : $q['status'], Clock::db(), $quizId]);
        });
    }

    public function archive(Principal $u, string $quizId): void
    {
        $this->own($u->userId, $quizId);
        $this->quizzes->archive($quizId, $u);
        $this->db->exec('UPDATE quizzes SET pending_review_version = NULL WHERE id = ?', [$quizId]);
    }

    /** @return array<string, mixed> */
    private function publicQuiz(string $quizId): array
    {
        return $this->db->one("SELECT * FROM quizzes WHERE id = ? AND quiz_type = 'community' AND status = 'published' AND visibility = 'public' AND current_version_id IS NOT NULL", [$quizId]) ?? throw HttpException::notFound('Quiz not found.');
    }

    public function rate(string $userId, string $quizId, int $rating, ?string $feedback): array
    {
        $q = $this->publicQuiz($quizId);
        if ($q['created_by'] === $userId) { throw HttpException::forbidden('You cannot rate your own quiz.'); }
        if ((int) $this->db->value("SELECT COUNT(*) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = ? AND a.user_id = ? AND a.status = 'submitted' AND a.correct_count + a.incorrect_count > 0", [$quizId, $userId]) === 0) {
            throw HttpException::forbidden('Take the quiz before rating it.');
        }
        $now = Clock::db();
        $this->db->transaction(function () use ($quizId, $userId, $rating, $feedback, $now, $q): void {
            $this->db->exec('INSERT INTO quiz_ratings (id, quiz_id, user_id, rating, feedback, created_at, updated_at) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE rating = VALUES(rating), feedback = VALUES(feedback), updated_at = VALUES(updated_at)', [Ids::uuidv7(), $quizId, $userId, $rating, $feedback, $now, $now]);
            $this->gam->onRated((string) $q['created_by'], $userId, $quizId, $rating);   // first rating of >= 4 pays the creator once per rater
        });
        $r = $this->db->one('SELECT ROUND(AVG(rating), 1) AS a, COUNT(*) AS n FROM quiz_ratings WHERE quiz_id = ? AND user_id ' . self::STUDENT, [$quizId]);
        return ['rating' => $rating, 'average' => (float) $r['a'], 'count' => (int) $r['n']];
    }

    public function report(string $userId, string $quizId, string $reason, ?string $description): string
    {
        $q = $this->publicQuiz($quizId);
        if ($q['created_by'] === $userId) { throw HttpException::forbidden('You cannot report your own quiz.'); }
        if ($this->db->one("SELECT 1 FROM quiz_reports WHERE quiz_id = ? AND reporter_user_id = ? AND status IN ('open','reviewing')", [$quizId, $userId]) !== null) { throw HttpException::conflict('ALREADY_REPORTED', 'You already reported this quiz; it is being reviewed.'); }
        $id = Ids::uuidv7();
        $this->db->transaction(function () use ($id, $quizId, $userId, $reason, $description): void {
            $this->db->exec('INSERT INTO quiz_reports (id, quiz_id, reporter_user_id, reason, description, created_at) VALUES (?,?,?,?,?,?)', [$id, $quizId, $userId, $reason, $description, Clock::db()]);
            $this->events->record($userId, 'content_reported', null, 'quiz', $quizId, ['reason' => $reason]);
        });
        return $id;
    }

    /** Public creator card: only what the leaderboard may show anyway. 404 unless the person has approved public quizzes (no user enumeration). @return array<string, mixed> */
    public function creator(string $creatorId, ?Principal $viewer = null): array
    {
        $u = $this->db->one("SELECT u.id, u.display_name FROM users u WHERE u.id = ? AND u.account_status = 'active' AND EXISTS (SELECT 1 FROM quizzes z WHERE z.created_by = u.id AND z.quiz_type = 'community' AND z.status = 'published' AND z.visibility = 'public')", [$creatorId]) ?? throw HttpException::notFound('Creator not found.');
        $quizzes = $this->db->all("SELECT z.id, z.title, z.difficulty, (SELECT COUNT(*) FROM questions WHERE quiz_version_id = z.current_version_id) AS question_count, (SELECT ROUND(AVG(rating), 1) FROM quiz_ratings WHERE quiz_id = z.id AND user_id " . self::STUDENT . ") AS rating, (SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = z.id AND user_id " . self::STUDENT . ") AS rating_n
            FROM quizzes z WHERE z.created_by = ? AND z.quiz_type = 'community' AND z.status = 'published' AND z.visibility = 'public' ORDER BY z.published_at DESC LIMIT 50", [$creatorId]);
        $score = (int) $this->db->value("SELECT COUNT(DISTINCT a.user_id) FROM quizzes z JOIN quiz_versions v ON v.quiz_id = z.id JOIN quiz_attempts a ON a.quiz_version_id = v.id AND a.status = 'submitted' AND a.user_id <> z.created_by AND a.user_id IN (SELECT id FROM users WHERE role = 'student') AND a.correct_count + a.incorrect_count > 0 AND (a.correct_count + a.incorrect_count) * 2 >= a.correct_count + a.incorrect_count + a.unanswered_count WHERE z.created_by = ? AND z.quiz_type = 'community' AND z.status = 'published'", [$creatorId]);
        return ['id' => $u['id'], 'displayName' => PersonName::forViewer($u['display_name'], $viewer !== null && ($viewer->isAdmin() || $viewer->userId === $creatorId)), 'level' => XpRules::level($this->gam->xp->total($creatorId)), 'badgesEarned' => $this->gam->badges->count($creatorId), 'creatorScore' => $score,
            'quizzes' => array_map(static fn(array $z): array => ['id' => $z['id'], 'title' => $z['title'], 'difficulty' => $z['difficulty'], 'questionCount' => (int) $z['question_count'], 'ratingAverage' => $z['rating'] === null ? null : (float) $z['rating'], 'ratingCount' => (int) $z['rating_n']], $quizzes)];
    }

    // ---- moderation (admin) ----

    /** @return list<array<string, mixed>> */
    public function queue(): array
    {
        $rows = $this->db->all("SELECT z.id, z.title, z.difficulty, z.updated_at, z.pending_review_version AS version, z.current_version_id, z.visibility, u.id AS creator_id, u.display_name,
                (SELECT COUNT(*) FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE v.quiz_id = z.id AND v.version_number = z.pending_review_version) AS question_count,
                (SELECT COUNT(*) FROM quiz_reports r WHERE r.quiz_id = z.id AND r.status IN ('open','reviewing')) AS open_reports
            FROM quizzes z JOIN users u ON u.id = z.created_by WHERE z.quiz_type = 'community' AND z.pending_review_version IS NOT NULL ORDER BY z.updated_at, z.id LIMIT 200");
        return array_map(static fn(array $r): array => ['quizId' => $r['id'], 'title' => $r['title'], 'difficulty' => $r['difficulty'], 'versionNumber' => (int) $r['version'], 'isRevision' => $r['current_version_id'] !== null && $r['visibility'] === 'public',
            'questionCount' => (int) $r['question_count'], 'openReports' => (int) $r['open_reports'], 'submittedAt' => Clock::iso($r['updated_at']), 'creator' => ['id' => $r['creator_id'], 'displayName' => $r['display_name']]], $rows);
    }

    /** @return array<string, mixed> */
    public function approve(Principal $admin, string $quizId): array
    {
        return $this->db->transaction(function () use ($admin, $quizId): array {
            $q = $this->db->one("SELECT * FROM quizzes WHERE id = ? AND quiz_type = 'community' FOR UPDATE", [$quizId]) ?? throw HttpException::notFound('Quiz not found.');
            if ($q['pending_review_version'] === null) { throw HttpException::conflict('NOTHING_PENDING', 'This quiz is not waiting for review.'); }
            $version = (int) $q['pending_review_version'];
            // An imported quiz is already published for its creator; approving only opens it to everyone.
            if (($this->quizzes->versionRow($quizId, $version)['published_at'] ?? null) === null) {
                $this->quizzes->publish($quizId, $admin, $version);   // re-validates and freezes exactly the reviewed version
            } else {
                $this->db->exec('UPDATE quizzes SET published_at = ? WHERE id = ?', [Clock::db(), $quizId]);
            }
            $this->db->exec("UPDATE quizzes SET visibility = 'public', pending_review_version = NULL, review_note = NULL, reviewed_by = ?, reviewed_at = ? WHERE id = ?", [$admin->userId, Clock::db(), $quizId]);
            $this->audit->audit($admin->userId, 'quiz.approved', 'quiz', $quizId, ['version' => $version, 'creator' => $q['created_by']]);
            $this->events->record((string) $q['created_by'], 'community_quiz_published', null, 'quiz', $quizId, ['version' => $version], 'community_quiz_published:' . $quizId . ':' . $version);
            $this->gam->onQuizApproved((string) $q['created_by'], $quizId);
            return ['status' => 'published', 'versionNumber' => $version, 'quizId' => $quizId];
        });
    }

    /** @return array<string, mixed> */
    public function reject(Principal $admin, string $quizId, string $note): array
    {
        return $this->db->transaction(function () use ($admin, $quizId, $note): array {
            $q = $this->db->one("SELECT * FROM quizzes WHERE id = ? AND quiz_type = 'community' FOR UPDATE", [$quizId]) ?? throw HttpException::notFound('Quiz not found.');
            if ($q['pending_review_version'] === null) { throw HttpException::conflict('NOTHING_PENDING', 'This quiz is not waiting for review.'); }
            $status = $q['current_version_id'] === null ? 'rejected' : $q['status'];
            $this->db->exec('UPDATE quizzes SET pending_review_version = NULL, status = ?, review_note = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?', [$status, $note, $admin->userId, Clock::db(), Clock::db(), $quizId]);
            $this->audit->audit($admin->userId, 'quiz.rejected', 'quiz', $quizId, ['version' => (int) $q['pending_review_version']]);
            return ['quizId' => $quizId, 'status' => $status];
        });
    }

    /** @return list<array<string, mixed>> */
    public function reports(?string $status): array
    {
        $rows = $this->db->all('SELECT r.*, z.title, z.status AS quiz_status, u.display_name FROM quiz_reports r JOIN quizzes z ON z.id = r.quiz_id JOIN users u ON u.id = r.reporter_user_id WHERE (? IS NULL OR r.status = ?) ORDER BY r.created_at DESC, r.id LIMIT 200', [$status, $status]);
        return array_map(static fn(array $r): array => ['id' => $r['id'], 'quiz' => ['id' => $r['quiz_id'], 'title' => $r['title'], 'status' => $r['quiz_status']], 'reporter' => ['id' => $r['reporter_user_id'], 'displayName' => $r['display_name']],
            'reason' => $r['reason'], 'description' => $r['description'], 'status' => $r['status'], 'resolutionNote' => $r['resolution_note'], 'createdAt' => Clock::iso($r['created_at']), 'reviewedAt' => Clock::iso($r['reviewed_at'])], $rows);
    }

    public function resolveReport(Principal $admin, string $id, string $status, ?string $note): void
    {
        if ($this->db->exec('UPDATE quiz_reports SET status = ?, resolution_note = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?', [$status, $note, $admin->userId, Clock::db(), $id]) === 0
            && $this->db->one('SELECT 1 FROM quiz_reports WHERE id = ?', [$id]) === null) { throw HttpException::notFound('Report not found.'); }
        $this->audit->audit($admin->userId, 'report.' . $status, 'report', $id);
    }
}
