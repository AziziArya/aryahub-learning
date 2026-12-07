<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Audit\AuditLog;

/**
 * Quiz authoring and versioning. A version is DRAFT (editable) until published, then frozen forever: changing a published
 * quiz creates version N+1, so every historical attempt keeps pointing at exactly what the student saw.
 * Immutability is enforced here (assertDraft) AND by database triggers where the host allows them.
 */
final class QuizService
{
    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    /** @return array<string, mixed> normalised definition @throws HttpException 400 with a per-path validation report */
    public function validateOrThrow(mixed $def): array
    {
        $issues = QuizSchema::validate($def);
        if ($issues !== []) {
            throw HttpException::validation(array_map(static fn(array $i): array => ['field' => $i['path'], 'message' => $i['message']], $issues));
        }
        return QuizSchema::normalize($def);
    }

    /** @return array{quizId: string, versionNumber: int} */
    public function create(Principal $actor, string $type, mixed $def, ?string $subjectId = null, ?string $topicId = null, string $visibility = 'public'): array
    {
        $norm = $this->validateOrThrow($def);
        $this->assertTopic($subjectId, $topicId);
        $quizId = Ids::uuidv7();
        $now = Clock::db();
        $this->db->transaction(function () use ($actor, $type, $norm, $subjectId, $topicId, $visibility, $quizId, $now): void {
            $this->db->exec(
                'INSERT INTO quizzes (id, title, description, subject_id, topic_id, created_by, quiz_type, visibility, status, difficulty, estimated_duration_minutes, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$quizId, $norm['title'], $norm['description'] ?: null, $subjectId, $topicId, $actor->userId, $type, $visibility, 'draft', $norm['difficulty'], $norm['estimated_duration_minutes'], $now, $now]);
            $this->insertVersion($quizId, 1, $norm, $actor->userId);
            $this->audit->audit($actor->userId, 'quiz.created', 'quiz', $quizId, ['type' => $type]);
        });
        return ['quizId' => $quizId, 'versionNumber' => 1];
    }

    /** Edits the open draft in place, or starts version N+1 when the latest version is already published. @return array{versionNumber: int, createdNewVersion: bool} */
    public function replaceDraft(string $quizId, Principal $actor, mixed $def): array
    {
        $norm = $this->validateOrThrow($def);
        return $this->db->transaction(function () use ($quizId, $actor, $norm): array {
            $quiz = $this->lockQuiz($quizId);
            $this->assertCanManage($quiz, $actor);
            $latest = $this->db->one('SELECT id, version_number, published_at FROM quiz_versions WHERE quiz_id = ? ORDER BY version_number DESC LIMIT 1', [$quizId]);
            if ($latest !== null && $latest['published_at'] === null) {
                $this->assertDraft($latest['id']);
                $this->db->exec('DELETE o FROM question_options o JOIN questions q ON q.id = o.question_id WHERE q.quiz_version_id = ?', [$latest['id']]);
                $this->db->exec('DELETE FROM questions WHERE quiz_version_id = ?', [$latest['id']]);
                $this->db->exec('UPDATE quiz_versions SET title = ?, description = ?, settings = ? WHERE id = ? AND published_at IS NULL', [$norm['title'], $norm['description'] ?: null, $this->settingsJson($norm), $latest['id']]);
                $this->insertQuestions($latest['id'], $norm);
                $n = (int) $latest['version_number']; $new = false;
            } else {
                $n = (int) ($latest['version_number'] ?? 0) + 1; $new = true;
                $this->insertVersion($quizId, $n, $norm, $actor->userId);
            }
            $this->db->exec('UPDATE quizzes SET updated_at = ? WHERE id = ?', [Clock::db(), $quizId]);
            $this->audit->audit($actor->userId, 'quiz.draft_saved', 'quiz', $quizId, ['version' => $n]);
            return ['versionNumber' => $n, 'createdNewVersion' => $new];
        });
    }

    /** Freezes a draft and makes it the version students start. @return array{versionNumber: int} */
    public function publish(string $quizId, Principal $actor, ?int $versionNumber = null): array
    {
        return $this->db->transaction(function () use ($quizId, $actor, $versionNumber): array {
            $quiz = $this->lockQuiz($quizId);
            $this->assertCanManage($quiz, $actor);

            $v = $versionNumber === null
                ? $this->db->one('SELECT * FROM quiz_versions WHERE quiz_id = ? ORDER BY version_number DESC LIMIT 1', [$quizId])
                : $this->db->one('SELECT * FROM quiz_versions WHERE quiz_id = ? AND version_number = ?', [$quizId, $versionNumber]);
            if ($v === null) { throw HttpException::notFound('Version not found.'); }
            if ($v['published_at'] !== null) { throw HttpException::conflict('ALREADY_PUBLISHED', 'That version is already published. Save changes as a new draft first.'); }
            $def = $this->loadDefinition($v['id']);
            if (QuizSchema::validate($def) !== []) { throw new HttpException(422, 'INVALID_QUIZ', 'The draft does not pass validation and cannot be published.'); }
            $now = Clock::db();
            if ($this->db->exec('UPDATE quiz_versions SET published_at = ? WHERE id = ? AND published_at IS NULL', [$now, $v['id']]) !== 1) {
                throw HttpException::conflict('ALREADY_PUBLISHED', 'That version was just published by someone else.');
            }
            $this->db->exec(
                "UPDATE quizzes SET current_version_id = ?, status = 'published', title = ?, description = ?, difficulty = ?, estimated_duration_minutes = ?,
                        published_at = COALESCE(published_at, ?), archived_at = NULL, updated_at = ? WHERE id = ?",
                [$v['id'], $def['title'], $def['description'] ?: null, $def['difficulty'], $def['estimated_duration_minutes'], $now, $now, $quizId]);
            $this->audit->audit($actor->userId, 'quiz.published', 'quiz', $quizId, ['version' => (int) $v['version_number']]);
            return ['versionNumber' => (int) $v['version_number']];
        });
    }

    public function archive(string $quizId, Principal $actor): void
    {
        $this->db->transaction(function () use ($quizId, $actor): void {
            $quiz = $this->lockQuiz($quizId);
            $this->assertCanManage($quiz, $actor);
            $this->db->exec(
                "UPDATE quizzes
                 SET status = 'archived',
                     archived_at = ?,
                     pending_review_version = NULL,
                     updated_at = ?
                 WHERE id = ?",
                [Clock::db(), Clock::db(), $quizId]
            );
            $this->audit->audit($actor->userId, 'quiz.archived', 'quiz', $quizId);
        });
    }

    /** Throws unless the version is still a draft. Every write path to questions/options calls this first. */
    public function assertDraft(string $versionId): void
    {
        $pub = $this->db->one('SELECT published_at FROM quiz_versions WHERE id = ?', [$versionId]);
        if ($pub === null) { throw HttpException::notFound('Version not found.'); }
        if ($pub['published_at'] !== null) { throw HttpException::conflict('VERSION_PUBLISHED', 'A published quiz version cannot be changed.'); }
    }

    /** @return array<string, mixed>|null */
    public function find(string $quizId): ?array { return $this->db->one('SELECT * FROM quizzes WHERE id = ?', [$quizId]); }

    /** @return list<array<string, mixed>> */
    public function versions(string $quizId): array
    {
        return array_map(static fn(array $r): array => ['id' => $r['id'], 'number' => (int) $r['version_number'], 'title' => $r['title'], 'published' => $r['published_at'] !== null, 'publishedAt' => Clock::iso($r['published_at']), 'createdAt' => Clock::iso($r['created_at'])],
            $this->db->all('SELECT id, version_number, title, published_at, created_at FROM quiz_versions WHERE quiz_id = ? ORDER BY version_number', [$quizId]));
    }

    /** @return array<string, mixed>|null */
    public function versionRow(string $quizId, int $n): ?array { return $this->db->one('SELECT * FROM quiz_versions WHERE quiz_id = ? AND version_number = ?', [$quizId, $n]); }

    /** Full definition INCLUDING the answer key (export / admin preview). Round-trips with QuizSchema. @return array<string, mixed> */
    public function loadDefinition(string $versionId): array
    {
        $v = $this->db->one('SELECT title, description, settings FROM quiz_versions WHERE id = ?', [$versionId]) ?? throw HttpException::notFound('Version not found.');
        $stored = json_decode((string) $v['settings'], true) ?: [];
        $def = ['schema_version' => QuizSchema::VERSION, 'title' => $v['title'], 'description' => (string) ($v['description'] ?? ''), 'difficulty' => $stored['meta']['difficulty'] ?? null,
                'estimated_duration_minutes' => $stored['meta']['estimated_duration_minutes'] ?? null, 'settings' => $stored['settings'] ?? [], 'questions' => []];
        foreach (['language', 'topic'] as $k) { if (!empty($stored['meta'][$k])) { $def[$k] = $stored['meta'][$k]; } }
        foreach ($this->questionRows($versionId) as $q) {
            $meta = json_decode((string) $q['metadata'], true) ?: [];
            $nq = ['id' => $meta['key'] ?? $q['id'], 'type' => $q['question_type'], 'prompt' => $q['prompt'], 'explanation' => (string) ($q['explanation'] ?? ''), 'points' => (int) $q['points'], 'difficulty' => $q['difficulty']];
            if ($q['question_type'] === 'true_false') { $nq['correct_answer'] = (bool) $q['options'][0]['is_correct']; }
            elseif (in_array($q['question_type'], QuizSchema::TEXT_TYPES, true)) { $nq['accepted_answers'] = array_column($q['options'], 'option_text'); $nq['case_sensitive'] = (bool) ($meta['case_sensitive'] ?? false); }
            elseif ($q['question_type'] === 'matching') { $nq['pairs'] = array_map(static fn(array $o): array => ['left' => $o['option_text'], 'right' => $o['match']], $q['options']); }
            elseif ($q['question_type'] === 'ordering') { $nq['items'] = array_column($q['options'], 'option_text'); }
            else { $nq['options'] = array_map(static fn(array $o): array => ['text' => $o['option_text'], 'correct' => (bool) $o['is_correct']], $q['options']); }
            foreach (['hint', 'topic'] as $k) { if (!empty($meta[$k])) { $nq[$k] = $meta[$k]; } }
            $def['questions'][] = $nq;
        }
        return $def;
    }

    /** @return list<array<string, mixed>> questions with options (answer key included: server-side use only) */
    public function questionRows(string $versionId): array
    {
        $qs = $this->db->all('SELECT id, question_type, prompt, explanation, position, points, difficulty, metadata FROM questions WHERE quiz_version_id = ? ORDER BY position', [$versionId]);
        $opts = [];
        foreach ($this->db->all('SELECT o.id, o.question_id, o.option_text, o.position, o.is_correct, o.metadata FROM question_options o JOIN questions q ON q.id = o.question_id WHERE q.quiz_version_id = ? ORDER BY o.position', [$versionId]) as $o) {
            $extra = json_decode((string) $o['metadata'], true) ?: [];
            unset($o['metadata']);
            $o['match'] = $extra['match'] ?? null; $o['key'] = $extra['key'] ?? null;
            $opts[$o['question_id']][] = $o;
        }
        foreach ($qs as &$q) {
            $q['options'] = $opts[$q['id']] ?? [];
            // fill_blank, matching and ordering share a column value with an older type; metadata.kind names the real one.
            $q['question_type'] = (json_decode((string) $q['metadata'], true) ?: [])['kind'] ?? $q['question_type'];
        }
        return $qs;
    }

    /** The quiz language of a stored version (for reading words aloud), or null when the author gave none. */
    public function language(string $versionId): ?string
    {
        return (json_decode((string) $this->db->value('SELECT settings FROM quiz_versions WHERE id = ?', [$versionId]), true) ?: [])['meta']['language'] ?? null;
    }

    /** @return array<string, mixed> settings with defaults, for a stored version */
    public function settings(string $versionId): array
    {
        $stored = json_decode((string) $this->db->value('SELECT settings FROM quiz_versions WHERE id = ?', [$versionId]), true) ?: [];
        return ($stored['settings'] ?? []) + ['time_limit_seconds' => null, 'shuffle_questions' => false, 'shuffle_options' => false, 'show_answers_after_submit' => true, 'max_attempts' => null, 'passing_percentage' => null];
    }

    public function assertCanManage(array $quiz, Principal $actor): void
    {
        if (!$actor->isAdmin() && $quiz['created_by'] !== $actor->userId) { throw HttpException::forbidden('You cannot change this quiz.'); }
        if (!$actor->isAdmin() && $quiz['quiz_type'] === 'official') { throw HttpException::forbidden('Official quizzes are managed by administrators.'); }
    }

    // ---- internals ----

    /** @return array<string, mixed> */
    private function lockQuiz(string $quizId): array
    {
        return $this->db->one('SELECT * FROM quizzes WHERE id = ? FOR UPDATE', [$quizId]) ?? throw HttpException::notFound('Quiz not found.');
    }

    private function assertTopic(?string $subjectId, ?string $topicId): void
    {
        if ($subjectId !== null && $this->db->one('SELECT 1 FROM subjects WHERE id = ?', [$subjectId]) === null) { throw HttpException::validation([['field' => 'subjectId', 'message' => 'Unknown subject.']]); }
        if ($topicId !== null && $this->db->one('SELECT 1 FROM topics WHERE id = ? AND (? IS NULL OR subject_id = ?)', [$topicId, $subjectId, $subjectId]) === null) { throw HttpException::validation([['field' => 'topicId', 'message' => 'Unknown topic for this subject.']]); }
    }

    /** @param array<string, mixed> $norm */
    private function settingsJson(array $norm): string
    {
        return json_encode(['settings' => $norm['settings'], 'meta' => ['difficulty' => $norm['difficulty'], 'estimated_duration_minutes' => $norm['estimated_duration_minutes']] + array_intersect_key($norm, ['language' => 1, 'topic' => 1])], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $norm */
    private function insertVersion(string $quizId, int $n, array $norm, string $userId): void
    {
        $id = Ids::uuidv7();
        $this->db->exec('INSERT INTO quiz_versions (id, quiz_id, version_number, schema_version, title, description, settings, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$id, $quizId, $n, QuizSchema::VERSION, $norm['title'], $norm['description'] ?: null, $this->settingsJson($norm), $userId, Clock::db()]);
        $this->insertQuestions($id, $norm);
    }

    /** @param array<string, mixed> $norm */
    private function insertQuestions(string $versionId, array $norm): void
    {
        $this->assertDraft($versionId);
        foreach ($norm['questions'] as $pos => $q) {
            $qid = Ids::uuidv7();
            $base = ['fill_blank' => 'short_answer', 'matching' => 'multiple_choice', 'ordering' => 'multiple_choice'][$q['type']] ?? $q['type'];
            $meta = ['key' => $q['id']] + ($base === 'short_answer' ? ['case_sensitive' => $q['case_sensitive']] : []) + ($base === $q['type'] ? [] : ['kind' => $q['type']])
                + array_intersect_key($q, ['hint' => 1, 'topic' => 1]);
            $this->db->exec('INSERT INTO questions (id, quiz_version_id, question_type, prompt, explanation, position, points, difficulty, metadata) VALUES (?,?,?,?,?,?,?,?,?)',
                [$qid, $versionId, $base, $q['prompt'], $q['explanation'] ?: null, $pos, $q['points'], $q['difficulty'], json_encode($meta, JSON_THROW_ON_ERROR)]);
            // The key is a random public name: for ordering items and matching choices the row ids would give the answer away.
            $key = static fn(): string => bin2hex(random_bytes(8));
            $rows = match ($q['type']) {
                'true_false' => [['True', $q['correct_answer'] === true], ['False', $q['correct_answer'] === false]],
                'matching' => array_map(static fn(array $x): array => [$x['left'], true, ['match' => $x['right'], 'key' => $key()]], $q['pairs']),
                'ordering' => array_map(static fn(string $x): array => [$x, true, ['key' => $key()]], $q['items']),
                'short_answer', 'fill_blank' => array_map(static fn(string $a): array => [$a, true], $q['accepted_answers']),
                default => array_map(static fn(array $o): array => [$o['text'], $o['correct']], $q['options']),
            };
            foreach ($rows as $p => $row) {
                $this->db->exec('INSERT INTO question_options (id, question_id, option_text, position, is_correct, metadata) VALUES (?,?,?,?,?,?)', [Ids::uuidv7(), $qid, $row[0], $p, $row[1] ? 1 : 0, json_encode((object) ($row[2] ?? []), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            }
        }
    }
}