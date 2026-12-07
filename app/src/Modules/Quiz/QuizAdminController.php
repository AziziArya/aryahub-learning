<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

/** Official-quiz authoring (routes are auth=admin). The same QuizService serves community authoring in Wave 2. */
final class QuizAdminController
{
    public function __construct(private readonly Database $db, private readonly QuizService $quizzes) {}

    private static function id(array $p): string
    {
        Validator::validate(['id' => $p['id'] ?? ''], ['id' => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        return $p['id'];
    }

    private static function num(array $p): int
    {
        if (!preg_match('/^[1-9]\d{0,5}$/', $p['n'] ?? '')) { throw HttpException::notFound('Version not found.'); }
        return (int) $p['n'];
    }

    private function me(Request $r): \AryaHub\Http\Principal { return $r->principal ?? throw HttpException::unauthorized(); }

    /** Dry run: returns the validation report and, when valid, the normalised definition. Never saves. */
    public function validate(Request $r): Response
    {
        $body = $r->json();
        $in = Validator::validate($body, ['definition' => ['type' => 'any', 'required' => true]]);
        $issues = QuizSchema::validate($in['definition']);
        return Response::json(['valid' => $issues === [], 'issues' => $issues] + ($issues === [] ? ['normalized' => QuizSchema::normalize($in['definition'])] : []));
    }

    public function create(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['definition' => ['type' => 'any', 'required' => true], 'subjectId' => ['type' => 'string', 'uuid' => true], 'topicId' => ['type' => 'string', 'uuid' => true]]);
        $res = $this->quizzes->create($this->me($r), 'official', $in['definition'], $in['subjectId'] ?? null, $in['topicId'] ?? null);
        return Response::json($res, 201);
    }

    public function list(Request $r): Response
    {
        $q = Validator::query($r->query, ['status' => ['type' => 'string', 'enum' => ['draft', 'pending_review', 'published', 'rejected', 'archived']], 'type' => ['type' => 'string', 'enum' => ['official', 'community']]]);
        $rows = $this->db->all(
            'SELECT z.id, z.title, z.quiz_type, z.status, z.difficulty, z.updated_at, z.published_at, z.current_version_id,
                    (SELECT MAX(version_number) FROM quiz_versions WHERE quiz_id = z.id) AS latest_version,
                    (SELECT version_number FROM quiz_versions WHERE id = z.current_version_id) AS live_version
               FROM quizzes z WHERE (? IS NULL OR z.status = ?) AND (? IS NULL OR z.quiz_type = ?) ORDER BY z.updated_at DESC LIMIT 200',
            [$q['status'] ?? null, $q['status'] ?? null, $q['type'] ?? null, $q['type'] ?? null]);
        return Response::json(['quizzes' => array_map(static fn(array $z): array => ['id' => $z['id'], 'title' => $z['title'], 'type' => $z['quiz_type'], 'status' => $z['status'], 'difficulty' => $z['difficulty'],
            'latestVersion' => (int) $z['latest_version'], 'liveVersion' => $z['live_version'] === null ? null : (int) $z['live_version'], 'updatedAt' => Clock::iso($z['updated_at']), 'publishedAt' => Clock::iso($z['published_at'])], $rows)]);
    }

    public function show(Request $r, array $p): Response
    {
        $q = $this->quizzes->find(self::id($p)) ?? throw HttpException::notFound('Quiz not found.');
        return Response::json(['quiz' => ['id' => $q['id'], 'title' => $q['title'], 'type' => $q['quiz_type'], 'status' => $q['status'], 'visibility' => $q['visibility'], 'subjectId' => $q['subject_id'], 'topicId' => $q['topic_id'], 'createdBy' => $q['created_by']],
            'versions' => $this->quizzes->versions($q['id'])]);
    }

    /** JSON export of one version INCLUDING the answer key, re-importable via create/draft. */
    public function export(Request $r, array $p): Response
    {
        $v = $this->quizzes->versionRow(self::id($p), self::num($p)) ?? throw HttpException::notFound('Version not found.');
        $res = Response::json($this->quizzes->loadDefinition($v['id']));
        $res->headers['Content-Disposition'] = 'attachment; filename="quiz-' . substr(self::id($p), 0, 8) . '-v' . self::num($p) . '.json"';
        return $res;
    }

    /** Exactly what a student would be shown for this version (no answer key), plus its settings. */
    public function preview(Request $r, array $p): Response
    {
        $v = $this->quizzes->versionRow(self::id($p), self::num($p)) ?? throw HttpException::notFound('Version not found.');
        $questions = array_map(static fn(array $q): array => ['id' => $q['id'], 'type' => $q['question_type'], 'prompt' => $q['prompt'], 'points' => (int) $q['points'],
            'options' => array_map(static fn(array $o): array => ['id' => $o['id'], 'text' => $o['option_text']], in_array($q['question_type'], \AryaHub\Modules\Quiz\QuizSchema::TEXT_TYPES, true) ? [] : $q['options'])], $this->quizzes->questionRows($v['id']));
        return Response::json(['preview' => ['title' => $v['title'], 'description' => $v['description'], 'published' => $v['published_at'] !== null, 'settings' => $this->quizzes->settings($v['id']), 'questions' => $questions]]);
    }

    public function saveDraft(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['definition' => ['type' => 'any', 'required' => true]]);
        return Response::json($this->quizzes->replaceDraft(self::id($p), $this->me($r), $in['definition']));
    }

    public function publish(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['versionNumber' => ['type' => 'int', 'min' => 1]]);

        $quiz = $this->quizzes->find(self::id($p)) ?? throw HttpException::notFound('Quiz not found.');

        if ($quiz['quiz_type'] === 'community') {
            throw HttpException::conflict(
                'COMMUNITY_MODERATION_REQUIRED',
                'Community quizzes must be published through the moderation workflow.'
            );
        }

        return Response::json($this->quizzes->publish(self::id($p), $this->me($r), $in['versionNumber'] ?? null));
    }

    public function archive(Request $r, array $p): Response
    {
        $this->quizzes->archive(self::id($p), $this->me($r));
        return Response::noContent();
    }
}
