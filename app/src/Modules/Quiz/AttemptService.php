<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

use AryaHub\Core\Clock;
use AryaHub\Core\Crypto;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Auth\PersonName;

/**
 * Student-facing quiz lifecycle: start/resume -> save answers -> submit -> result. The server is the only authority on
 * correctness, score, timing and attempt limits. The client never sends (and is never believed about) "correct" or "score".
 */
final class AttemptService
{
    /**
     * Timer contract. deadline = started_at + time_limit. Answers and submissions are accepted up to deadline + GRACE_SECONDS,
     * INCLUSIVE and compared at millisecond precision. An attempt is "timed out" only when it is finalised after that point
     * (by a late submit, by the student returning, or by cron): then only saved answers count and duration is the limit.
     * Submitting exactly at the deadline, or inside the grace window, is a normal on-time submission (duration capped at the limit).
     * Seconds of tolerance after the deadline for network latency. */
    public const GRACE_SECONDS = 5;

    /** @var list<callable(array<string, mixed> $attempt, array<string, mixed> $result, string $quizId): void> hooks run inside the submit transaction (XP, challenges, ...) */
    private array $listeners = [];

    private readonly AnswerHistory $history;

    public function __construct(private readonly Database $db, private readonly QuizService $quizzes, private readonly EventRecorder $events, ?AnswerHistory $history = null)
    {
        $this->history = $history ?? new AnswerHistory($db);
    }

    /** @param callable(array<string, mixed>, array<string, mixed>, string): void $fn */
    public function onSubmitted(callable $fn): void { $this->listeners[] = $fn; }

    // ---------- discovery ----------

    /** Quizzes a student may start: published, with a frozen current version, official or public. @return array<string, mixed> */
    public function visibleQuiz(string $quizId, string $viewerId): array
    {
        // A student's own published quiz is open to them even while it is not public.
        $q = $this->db->one("SELECT * FROM quizzes WHERE id = ? AND status = 'published' AND current_version_id IS NOT NULL AND (quiz_type = 'official' OR visibility = 'public' OR created_by = ?)", [$quizId, $viewerId]);
        return $q ?? throw HttpException::notFound('Quiz not found.');
    }

    /** @return list<array<string, mixed>> */
    public function listFor(Principal $u, ?string $subjectId = null, ?string $type = null): array
    {
        $rows = $this->db->all(
            "SELECT z.id, z.title, z.description, z.quiz_type, z.created_by, z.difficulty, z.estimated_duration_minutes, z.subject_id, z.topic_id, z.current_version_id, z.published_at,
                    (SELECT display_name FROM users WHERE id = z.created_by) AS creator_name,
                    (SELECT ROUND(AVG(rating), 1) FROM quiz_ratings WHERE quiz_id = z.id AND user_id IN (SELECT id FROM users WHERE role = 'student')) AS rating_avg, (SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = z.id AND user_id IN (SELECT id FROM users WHERE role = 'student')) AS rating_n,
                    (SELECT COUNT(*) FROM questions WHERE quiz_version_id = z.current_version_id) AS question_count,
                    (SELECT COUNT(*) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = z.id AND a.user_id = ? AND a.status = 'submitted') AS my_attempts,
                    (SELECT MAX(a.percentage) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = z.id AND a.user_id = ? AND a.status = 'submitted') AS my_best,
                    (SELECT a.id FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = z.id AND a.user_id = ? AND a.status = 'in_progress' LIMIT 1) AS open_attempt
               FROM quizzes z WHERE z.status = 'published' AND z.current_version_id IS NOT NULL AND (z.quiz_type = 'official' OR z.visibility = 'public' OR z.created_by = ?)
                AND (? IS NULL OR z.subject_id = ?) AND (? IS NULL OR z.quiz_type = ?) ORDER BY z.published_at DESC, z.id DESC LIMIT 200",
            [$u->userId, $u->userId, $u->userId, $u->userId, $subjectId, $subjectId, $type, $type]);
        return array_map(fn(array $r): array => $this->summary($r, $u) + ['myAttempts' => (int) $r['my_attempts'], 'myBestPercentage' => $r['my_best'] === null ? null : (float) $r['my_best'], 'openAttemptId' => $r['open_attempt']], $rows);
    }

    /** @return array<string, mixed> */
    public function detailFor(Principal $u, string $quizId): array
    {
        $q = $this->visibleQuiz($quizId, $u->userId);
        $s = $this->quizzes->settings($q['current_version_id']);
        $q['question_count'] = (int) $this->db->value('SELECT COUNT(*) FROM questions WHERE quiz_version_id = ?', [$q['current_version_id']]);
        $extra = $this->db->one('SELECT (SELECT display_name FROM users WHERE id = ?) AS creator_name, ROUND(AVG(rating), 1) AS rating_avg, COUNT(*) AS rating_n FROM quiz_ratings WHERE quiz_id = ? AND user_id IN (SELECT id FROM users WHERE role = \'student\')', [$q['created_by'], $quizId]);
        $q += $extra ?? [];
        $used = (int) $this->db->value("SELECT COUNT(*) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = ? AND a.user_id = ? AND a.status <> 'in_progress'", [$quizId, $u->userId]);
        $open = $this->db->value("SELECT a.id FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = ? AND a.user_id = ? AND a.status = 'in_progress' LIMIT 1", [$quizId, $u->userId]);
        $this->events->record($u->userId, 'quiz_viewed', null, 'quiz', $quizId);
        return $this->summary($q, $u) + ['own' => $q['created_by'] === $u->userId, 'attemptsUsed' => $used, 'attemptsRemaining' => $s['max_attempts'] === null ? null : max(0, $s['max_attempts'] - $used), 'openAttemptId' => $open];
    }

    /** @param array<string, mixed> $q @return array<string, mixed> */
    private function summary(array $q, Principal $viewer): array
    {
        $s = $this->quizzes->settings($q['current_version_id']);
        return ['id' => $q['id'], 'title' => $q['title'], 'description' => $q['description'], 'type' => $q['quiz_type'], 'difficulty' => $q['difficulty'], 'estimatedMinutes' => $q['estimated_duration_minutes'] === null ? null : (int) $q['estimated_duration_minutes'],
            'subjectId' => $q['subject_id'], 'topicId' => $q['topic_id'], 'questionCount' => (int) ($q['question_count'] ?? 0),
            'timeLimitSeconds' => $s['time_limit_seconds'], 'maxAttempts' => $s['max_attempts'], 'passingPercentage' => $s['passing_percentage']]
            + ($q['quiz_type'] === 'community' ? ['creator' => ['id' => $q['created_by'], 'displayName' => PersonName::forViewer($q['creator_name'] ?? null, $viewer->isAdmin() || $viewer->userId === $q['created_by'])], 'rating' => ['average' => ($q['rating_avg'] ?? null) === null ? null : (float) $q['rating_avg'], 'count' => (int) ($q['rating_n'] ?? 0)]] : []);
    }

    // ---------- attempt lifecycle ----------

    /** Starts a new attempt or resumes the open one. @return array<string, mixed> */
    public function start(Principal $u, string $quizId): array
    {
        $quiz = $this->visibleQuiz($quizId, $u->userId);
        $vid = $quiz['current_version_id'];
        $settings = $this->quizzes->settings($vid);
        try {
            $attemptId = $this->db->transaction(function () use ($u, $quizId, $vid, $settings): string {
                $open = $this->db->one("SELECT * FROM quiz_attempts WHERE user_id = ? AND quiz_version_id = ? AND status = 'in_progress' FOR UPDATE", [$u->userId, $vid]);
                if ($open !== null) {
                    if (!$this->isExpired($open, $settings)) { return $open['id']; }   // resume
                    $this->finalize($open, $settings, true);                            // timed out while away: score what was saved, then allow a fresh attempt (if any are left)
                }
                if ($settings['max_attempts'] !== null) {
                    $used = (int) $this->db->value("SELECT COUNT(*) FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = ? AND a.user_id = ? AND a.status <> 'in_progress'", [$quizId, $u->userId]);
                    if ($used >= $settings['max_attempts']) { throw HttpException::conflict('ATTEMPT_LIMIT', 'You have used all attempts for this quiz.'); }
                }
                $id = Ids::uuidv7();
                $this->db->exec('INSERT INTO quiz_attempts (id, quiz_version_id, user_id, started_at) VALUES (?,?,?,?)', [$id, $vid, $u->userId, Clock::db()]);
                $this->events->record($u->userId, 'quiz_started', $u->sessionId, 'quiz', $quizId, ['attemptId' => $id], 'quiz_started:' . $id);
                return $id;
            });
        } catch (DatabaseException $e) {
            if (!$e->isDuplicateKey()) { throw $e; }   // two simultaneous starts: the UNIQUE open-attempt key let exactly one in
            $attemptId = (string) $this->db->value("SELECT id FROM quiz_attempts WHERE user_id = ? AND quiz_version_id = ? AND status = 'in_progress'", [$u->userId, $vid]);
        }
        return $this->state($u, $attemptId);
    }

    /** In-progress: questions without the key + saved answers + time left. Submitted: the result. @return array<string, mixed> */
    public function state(Principal $u, string $attemptId): array
    {
        $a = $this->ownAttempt($u, $attemptId);
        $vid = $a['quiz_version_id'];
        $settings = $this->quizzes->settings($vid);
        if ($a['status'] === 'in_progress' && $this->isExpired($a, $settings)) {
            $this->db->transaction(function () use ($attemptId, $u, $settings): void {
                $locked = $this->db->one("SELECT * FROM quiz_attempts WHERE id = ? AND user_id = ? AND status = 'in_progress' FOR UPDATE", [$attemptId, $u->userId]);
                if ($locked !== null) { $this->finalize($locked, $settings, true); }
            });
            $a = $this->ownAttempt($u, $attemptId);
        }
        if ($a['status'] !== 'in_progress') {
            return $a['status'] === 'submitted' ? $this->result($u, $attemptId, false) : ['attemptId' => $attemptId, 'status' => $a['status']];
        }
        $limit = $settings['time_limit_seconds'];
        $expires = $limit === null ? null : Clock::plus("+$limit seconds", $a['started_at']);
        return [
            'attemptId' => $attemptId, 'status' => 'in_progress', 'quizId' => $this->db->value('SELECT quiz_id FROM quiz_versions WHERE id = ?', [$vid]),
            'startedAt' => Clock::iso($a['started_at']), 'expiresAt' => Clock::iso($expires), 'remainingSeconds' => $expires === null ? null : max(0, Clock::ts($expires) - Clock::now()->getTimestamp()),
            'language' => $this->quizzes->language($vid), 'questions' => $this->studentQuestions($vid, $attemptId, $settings), 'answers' => $this->savedAnswers($attemptId),
        ];
    }

    /**
     * @param mixed $payload null (clear) | {optionIds: [...]} | {text: "..."}
     * @param int|null $visibleMs research only: how long the question was on screen since its previous save, as the quiz player reports it
     * @return array<string, mixed>
     */
    public function saveAnswer(Principal $u, string $attemptId, string $questionId, mixed $payload, ?int $visibleMs = null): array
    {
        $out = $this->db->transaction(function () use ($u, $attemptId, $questionId, $payload, $visibleMs): array {
            $a = $this->lockOwn($u, $attemptId);
            if ($a['status'] !== 'in_progress') { throw HttpException::conflict('ATTEMPT_CLOSED', 'This attempt is already finished.'); }
            $settings = $this->quizzes->settings($a['quiz_version_id']);
            if ($this->isExpired($a, $settings)) { $this->finalize($a, $settings, true); return ['expired' => true]; }
            $first = $this->applyAnswer($a, $questionId, $payload, 'autosave', $visibleMs);
            if ($first) { $this->events->record($u->userId, 'question_answered', $u->sessionId, 'question', $questionId, ['attemptId' => $attemptId], 'question_answered:' . $attemptId . ':' . $questionId); }
            return ['expired' => false];
        });
        if ($out['expired']) { throw HttpException::conflict('TIME_EXPIRED', 'Time is up. Your saved answers were submitted.'); }
        return ['saved' => true];
    }

    /** Idempotent: submitting an already-submitted attempt returns the same result. @param array<string, mixed>|null $batch questionId => payload @return array<string, mixed> */
    public function submit(Principal $u, string $attemptId, ?array $batch = null): array
    {
        $this->db->transaction(function () use ($u, $attemptId, $batch): void {
            $a = $this->lockOwn($u, $attemptId);
            if ($a['status'] === 'submitted') { return; }
            if ($a['status'] !== 'in_progress') { throw HttpException::conflict('ATTEMPT_CLOSED', 'This attempt was abandoned and cannot be submitted.'); }
            $settings = $this->quizzes->settings($a['quiz_version_id']);
            $expired = $this->isExpired($a, $settings);
            if (!$expired && $batch !== null) {
                foreach ($batch as $qid => $payload) { $this->applyAnswer($a, (string) $qid, $payload, 'submit', null); }   // answers sent after the deadline are NOT counted
            }
            $this->finalize($a, $settings, $expired);
        });
        return $this->result($u, $attemptId, false);
    }

    public function abandon(Principal $u, string $attemptId): void
    {
        $this->db->transaction(function () use ($u, $attemptId): void {
            $a = $this->lockOwn($u, $attemptId);
            if ($a['status'] !== 'in_progress') { return; }
            $this->db->exec("UPDATE quiz_attempts SET status = 'abandoned' WHERE id = ? AND status = 'in_progress'", [$attemptId]);
            $this->events->record($u->userId, 'quiz_abandoned', $u->sessionId, 'quiz', (string) $this->db->value('SELECT quiz_id FROM quiz_versions WHERE id = ?', [$a['quiz_version_id']]), ['attemptId' => $attemptId], 'quiz_abandoned:' . $attemptId);
        });
    }

    /** Scored review of a submitted attempt. Correct answers/explanations appear only if the quiz setting allows. @return array<string, mixed> */
    public function result(Principal $u, string $attemptId, bool $recordReview = true): array
    {
        $a = $this->ownAttempt($u, $attemptId);
        if ($a['status'] !== 'submitted') { throw HttpException::conflict('NOT_SUBMITTED', 'This attempt has no result yet.'); }
        $vid = $a['quiz_version_id'];
        $v = $this->db->one('SELECT quiz_id, version_number FROM quiz_versions WHERE id = ?', [$vid]);
        $settings = $this->quizzes->settings($vid);
        $reveal = (bool) $settings['show_answers_after_submit'];
        $saved = $this->savedAnswers($attemptId);
        $rows = $this->db->all('SELECT question_id, is_correct, points_earned FROM quiz_answers WHERE attempt_id = ?', [$attemptId]);
        $graded = [];
        foreach ($rows as $r) { $graded[$r['question_id']] = $r; }
        $review = [];
        foreach ($this->quizzes->questionRows($vid) as $q) {
            $g = $graded[$q['id']] ?? null;
            $status = $g === null || $g['is_correct'] === null ? 'unanswered' : ((int) $g['is_correct'] === 1 ? 'correct' : 'incorrect');
            $item = ['questionId' => $q['id'], 'type' => $q['question_type'], 'prompt' => $q['prompt'], 'points' => (int) $q['points'], 'pointsEarned' => $g === null ? 0 : (int) round((float) $g['points_earned']), 'status' => $status, 'answer' => $saved[$q['id']] ?? null];
            $text = in_array($q['question_type'], QuizSchema::TEXT_TYPES, true);
            if ($q['question_type'] === 'matching') {
                $rights = array_column($q['options'], 'match', 'key');
                $given = $saved[$q['id']]['matches'] ?? [];
                $item['pairs'] = array_map(static fn(array $o): array => ['left' => $o['option_text'], 'chosen' => $rights[$given[$o['id']] ?? ''] ?? null]
                    + ($reveal ? ['right' => $o['match']] : []), $q['options']);
            } elseif ($q['question_type'] === 'ordering') {
                $texts = array_column($q['options'], 'option_text', 'key');
                $item['yourOrder'] = array_map(static fn(string $k): ?string => $texts[$k] ?? null, $saved[$q['id']]['order'] ?? []);
                if ($reveal) { $item['correctOrder'] = array_column($q['options'], 'option_text'); }
            } elseif (!$text) {
                $picked = $saved[$q['id']]['optionIds'] ?? [];
                $item['options'] = array_map(static fn(array $o): array => ['id' => $o['id'], 'text' => $o['option_text'], 'selected' => in_array($o['id'], $picked, true)] + ($reveal ? ['correct' => (bool) $o['is_correct']] : []), $q['options']);
            }
            if ($reveal) {
                if ($text) { $item['acceptedAnswers'] = array_column($q['options'], 'option_text'); }
                $item['explanation'] = $q['explanation'];
            }
            $review[] = $item;
        }
        $pass = $settings['passing_percentage'];
        if ($recordReview) { $this->events->record($u->userId, 'quiz_reviewed', null, 'quiz', $v['quiz_id'], ['attemptId' => $attemptId], 'quiz_reviewed:' . $attemptId); }
        return [
            'attemptId' => $attemptId, 'status' => 'submitted', 'quizId' => $v['quiz_id'], 'versionNumber' => (int) $v['version_number'],
            'startedAt' => Clock::iso($a['started_at']), 'submittedAt' => Clock::iso($a['submitted_at']), 'durationSeconds' => (int) $a['duration_seconds'],
            'score' => (float) $a['score'], 'maxScore' => (float) $a['max_score'], 'percentage' => (float) $a['percentage'],
            'correct' => (int) $a['correct_count'], 'incorrect' => (int) $a['incorrect_count'], 'unanswered' => (int) $a['unanswered_count'],
            'passed' => $pass === null ? null : (float) $a['percentage'] >= $pass, 'timedOut' => (bool) $a['timed_out'],
            'answersRevealed' => $reveal, 'language' => $this->quizzes->language($vid), 'questions' => $review,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function history(Principal $u, string $quizId): array
    {
        $rows = $this->db->all('SELECT a.id, a.status, a.started_at, a.submitted_at, a.score, a.max_score, a.percentage, v.version_number FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = ? AND a.user_id = ? ORDER BY a.started_at DESC LIMIT 100', [$quizId, $u->userId]);
        return array_map(static fn(array $r): array => ['attemptId' => $r['id'], 'status' => $r['status'], 'versionNumber' => (int) $r['version_number'], 'startedAt' => Clock::iso($r['started_at']), 'submittedAt' => Clock::iso($r['submitted_at']),
            'score' => $r['score'] === null ? null : (float) $r['score'], 'maxScore' => $r['max_score'] === null ? null : (float) $r['max_score'], 'percentage' => $r['percentage'] === null ? null : (float) $r['percentage']], $rows);
    }

    /** Cron: finalize timed-out attempts and close attempts left open for 2+ days. */
    public function sweep(): array
    {
        $done = 0; $abandoned = 0;
        foreach ($this->db->all("SELECT id FROM quiz_attempts WHERE status = 'in_progress' AND started_at < ? LIMIT 500", [Clock::plus('-5 minutes')]) as $r) {
            $this->db->transaction(function () use ($r, &$done, &$abandoned): void {
                $a = $this->db->one("SELECT * FROM quiz_attempts WHERE id = ? AND status = 'in_progress' FOR UPDATE", [$r['id']]);
                if ($a === null) { return; }
                $s = $this->quizzes->settings($a['quiz_version_id']);
                if ($s['time_limit_seconds'] !== null && $this->isExpired($a, $s)) { $this->finalize($a, $s, true); $done++; }
                elseif (Clock::ts($a['started_at']) < Clock::now()->getTimestamp() - 2 * 86400) { $this->db->exec("UPDATE quiz_attempts SET status = 'abandoned' WHERE id = ?", [$a['id']]); $abandoned++; }
            });
        }
        return ['autoSubmitted' => $done, 'abandoned' => $abandoned];
    }

    // ---------- internals ----------

    /** @param array<string, mixed> $a @param array<string, mixed> $settings */
    private function isExpired(array $a, array $settings): bool
    {
        $limit = $settings['time_limit_seconds'];
        return $limit !== null && Clock::nowMs() > Clock::ms($a['started_at']) + ($limit + self::GRACE_SECONDS) * 1000;
    }

    /** @return array<string, mixed> */
    private function ownAttempt(Principal $u, string $attemptId): array
    {
        if (!Ids::isUuid($attemptId)) { throw HttpException::notFound('Attempt not found.'); }
        // Someone else's attempt looks exactly like a missing one.
        return $this->db->one('SELECT * FROM quiz_attempts WHERE id = ? AND user_id = ?', [$attemptId, $u->userId]) ?? throw HttpException::notFound('Attempt not found.');
    }

    /** @return array<string, mixed> */
    private function lockOwn(Principal $u, string $attemptId): array
    {
        if (!Ids::isUuid($attemptId)) { throw HttpException::notFound('Attempt not found.'); }
        return $this->db->one('SELECT * FROM quiz_attempts WHERE id = ? AND user_id = ? FOR UPDATE', [$attemptId, $u->userId]) ?? throw HttpException::notFound('Attempt not found.');
    }

    /** @param array<string, mixed> $settings @return list<array<string, mixed>> */
    private function studentQuestions(string $vid, string $seed, array $settings): array
    {
        $qs = [];
        $mix = static function (array $list, string $salt) use ($seed): array {
            usort($list, static fn(array $x, array $y): int => strcmp(Crypto::hmac($seed . $x['id'], $salt), Crypto::hmac($seed . $y['id'], $salt)));
            return $list;
        };
        foreach ($this->quizzes->questionRows($vid) as $q) {
            $meta = json_decode((string) $q['metadata'], true) ?: [];
            $text = in_array($q['question_type'], QuizSchema::TEXT_TYPES, true);
            $opts = array_map(static fn(array $o): array => ['id' => $o['id'], 'text' => $o['option_text']], $text ? [] : $q['options']);   // never is_correct, never typed answers
            $extra = isset($meta['hint']) ? ['hint' => $meta['hint']] : [];
            if ($q['question_type'] === 'matching') {
                $extra['choices'] = $mix(array_map(static fn(array $o): array => ['id' => $o['key'], 'text' => $o['match']], $q['options']), 'm');
            } elseif ($q['question_type'] === 'ordering') {
                $right = array_column($q['options'], 'key');
                $opts = $mix(array_map(static fn(array $o): array => ['id' => $o['key'], 'text' => $o['option_text']], $q['options']), 'r');
                if (array_column($opts, 'id') === $right) { $opts[] = array_shift($opts); }   // never hand out the solved order
            }
            if ($settings['shuffle_options'] && in_array($q['question_type'], ['single_choice', 'multiple_choice'], true)) { usort($opts, fn($x, $y) => strcmp(Crypto::hmac($seed . $x['id'], 'o'), Crypto::hmac($seed . $y['id'], 'o'))); }
            $qs[] = ['id' => $q['id'], 'type' => $q['question_type'], 'prompt' => $q['prompt'], 'points' => (int) $q['points'], 'options' => $opts] + $extra;
        }
        if ($settings['shuffle_questions']) { usort($qs, fn($x, $y) => strcmp(Crypto::hmac($seed . $x['id'], 'q'), Crypto::hmac($seed . $y['id'], 'q'))); }
        return $qs;
    }

    /** @return array<string, array<string, mixed>> */
    private function savedAnswers(string $attemptId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT question_id, answer_value FROM quiz_answers WHERE attempt_id = ?', [$attemptId]) as $r) { $out[$r['question_id']] = json_decode((string) $r['answer_value'], true) ?: []; }
        return $out;
    }

    /** Validates and stores one answer, and records it in the answer history. Returns true when this is the first answer for the question. @param array<string, mixed> $a */
    private function applyAnswer(array $a, string $questionId, mixed $payload, string $source, ?int $visibleMs): bool
    {
        $q = null;
        foreach ($this->quizzes->questionRows($a['quiz_version_id']) as $row) { if ($row['id'] === $questionId) { $q = $row; break; } }
        if ($q === null) { throw HttpException::notFound('Question not found in this attempt.'); }
        $norm = $this->normalizeAnswer($q, $payload);
        $stored = $this->db->value('SELECT answer_value FROM quiz_answers WHERE attempt_id = ? AND question_id = ?', [$a['id'], $questionId]);
        $existing = $stored !== null;
        $before = $existing ? (json_decode((string) $stored, true) ?: []) : null;
        $this->history->record($a, $questionId, $q['question_type'], $before, $norm, $source, $visibleMs);
        if ($norm === null) { $this->db->exec('DELETE FROM quiz_answers WHERE attempt_id = ? AND question_id = ?', [$a['id'], $questionId]); return false; }
        $single = isset($norm['optionIds']) && count($norm['optionIds']) === 1 ? $norm['optionIds'][0] : null;
        $this->db->exec(
            'INSERT INTO quiz_answers (id, attempt_id, question_id, selected_option_id, answer_value, answered_at) VALUES (?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE selected_option_id = VALUES(selected_option_id), answer_value = VALUES(answer_value), answered_at = VALUES(answered_at), is_correct = NULL, points_earned = NULL',
            [Ids::uuidv7(), $a['id'], $questionId, $q['question_type'] === 'multiple_choice' ? null : $single, json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), Clock::db()]);
        return !$existing;
    }

    /** @param array<string, mixed> $q @return array<string, mixed>|null null = clear the answer */
    private function normalizeAnswer(array $q, mixed $payload): ?array
    {
        if ($payload === null) { return null; }
        $bad = static fn(string $f, string $m): HttpException => HttpException::validation([['field' => $f, 'message' => $m]]);
        if (!is_array($payload)) { throw $bad('answer', 'Send an object.'); }
        if ($q['question_type'] === 'matching') {
            if (array_keys($payload) !== ['matches'] || !is_array($payload['matches'])) { throw $bad('matches', 'Send {"matches": {optionId: choiceId}}.'); }
            $lefts = array_column($q['options'], 'id'); $keys = array_column($q['options'], 'key'); $out = []; $used = [];
            foreach ($payload['matches'] as $left => $choice) {
                if (!in_array((string) $left, $lefts, true) || !is_string($choice) || !in_array($choice, $keys, true)) { throw new HttpException(422, 'INVALID_OPTION', 'That option does not belong to this question.'); }
                if (isset($used[$choice])) { throw $bad('matches', 'Each choice can be used once.'); }
                $used[$choice] = true; $out[(string) $left] = $choice;
            }
            return $out === [] ? null : ['matches' => $out];
        }
        if ($q['question_type'] === 'ordering') {
            if (array_keys($payload) !== ['order'] || !is_array($payload['order']) || !array_is_list($payload['order'])) { throw $bad('order', 'Send {"order": ["..."]}.'); }
            if ($payload['order'] === []) { return null; }
            $keys = array_column($q['options'], 'key');
            foreach ($payload['order'] as $k) { if (!is_string($k) || !in_array($k, $keys, true)) { throw new HttpException(422, 'INVALID_OPTION', 'That option does not belong to this question.'); } }
            if (count($payload['order']) !== count($keys) || count(array_unique($payload['order'])) !== count($keys)) { throw $bad('order', 'Put every item once.'); }
            return ['order' => $payload['order']];
        }
        if (in_array($q['question_type'], QuizSchema::TEXT_TYPES, true)) {
            if (array_keys($payload) !== ['text'] || !is_string($payload['text'])) { throw $bad('text', 'Send {"text": "..."}.'); }
            $t = trim($payload['text']);
            if (mb_strlen($t) > 500) { throw $bad('text', 'Use at most 500 characters.'); }
            return $t === '' ? null : ['text' => $t];
        }
        if (array_keys($payload) !== ['optionIds'] || !is_array($payload['optionIds']) || !array_is_list($payload['optionIds'])) { throw $bad('optionIds', 'Send {"optionIds": ["..."]}.'); }
        $ids = [];
        foreach ($payload['optionIds'] as $id) { if (!is_string($id)) { throw $bad('optionIds', 'Option ids must be text.'); } $ids[$id] = true; }
        $ids = array_keys($ids);
        if ($ids === []) { return null; }
        $valid = array_column($q['options'], 'id');
        foreach ($ids as $id) { if (!in_array($id, $valid, true)) { throw new HttpException(422, 'INVALID_OPTION', 'That option does not belong to this question.'); } }
        if ($q['question_type'] !== 'multiple_choice' && count($ids) !== 1) { throw $bad('optionIds', 'Choose exactly one option.'); }
        return ['optionIds' => $ids];
    }

    /** Scores and closes an attempt. Must run inside a transaction that holds the attempt row lock. @param array<string, mixed> $a @param array<string, mixed> $settings */
    private function finalize(array $a, array $settings, bool $timedOut): void
    {
        $vid = $a['quiz_version_id'];
        $questions = array_map(static fn(array $q): array => [
            'id' => $q['id'], 'type' => $q['question_type'], 'points' => (int) $q['points'], 'case_sensitive' => (bool) ((json_decode((string) $q['metadata'], true) ?: [])['case_sensitive'] ?? false),
            'options' => array_map(static fn(array $o): array => ['id' => $o['id'], 'text' => $o['option_text'], 'is_correct' => (int) $o['is_correct'] === 1, 'key' => $o['key']], $q['options']),
        ], $this->quizzes->questionRows($vid));
        $answers = $this->savedAnswers($a['id']);
        $r = Scorer::score($questions, $answers);
        foreach ($r['perQuestion'] as $qid => $p) {
            if (isset($answers[$qid])) { $this->db->exec('UPDATE quiz_answers SET is_correct = ?, points_earned = ? WHERE attempt_id = ? AND question_id = ?', [$p['status'] === 'correct' ? 1 : 0, $p['points'], $a['id'], $qid]); }
        }
        $limit = $settings['time_limit_seconds'];
        $elapsed = intdiv(max(0, Clock::nowMs() - Clock::ms($a['started_at'])), 1000);
        $duration = $limit === null ? $elapsed : ($timedOut ? $limit : min($elapsed, $limit));
        $n = $this->db->exec("UPDATE quiz_attempts SET status = 'submitted', submitted_at = ?, score = ?, max_score = ?, percentage = ?, duration_seconds = ?, correct_count = ?, incorrect_count = ?, unanswered_count = ?, timed_out = ? WHERE id = ? AND status = 'in_progress'",
            [Clock::db(), $r['score'], $r['maxScore'], $r['percentage'], $duration, $r['correct'], $r['incorrect'], $r['unanswered'], $timedOut ? 1 : 0, $a['id']]);
        if ($n !== 1) { throw HttpException::conflict('ATTEMPT_CLOSED', 'This attempt is already finished.'); }
        $quizId = (string) $this->db->value('SELECT quiz_id FROM quiz_versions WHERE id = ?', [$vid]);
        $this->events->record($a['user_id'], 'quiz_submitted', null, 'quiz', $quizId, ['attemptId' => $a['id'], 'percentage' => $r['percentage'], 'timedOut' => $timedOut, 'durationSeconds' => $duration], 'quiz_submitted:' . $a['id']);
        foreach ($this->listeners as $fn) { $fn($a + ['percentage' => $r['percentage']], $r, $quizId); }
    }
}
