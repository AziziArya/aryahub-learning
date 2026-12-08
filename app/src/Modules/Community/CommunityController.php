<?php
declare(strict_types=1);

namespace AryaHub\Modules\Community;

use AryaHub\Http\ApiController;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;
use AryaHub\Modules\Quiz\QuizSchema;
use AryaHub\Modules\Quiz\QuizService;

/** Student routes (auth=user) plus the admin moderation routes (auth=admin, enforced by the Kernel). */
final class CommunityController extends ApiController
{
    public function __construct(private readonly CommunityService $svc, private readonly QuizService $quizzes) {}

    private static function version(array $p): int
    {
        if (!preg_match('/^[1-9]\d{0,5}$/', $p['n'] ?? '')) { throw HttpException::notFound('Version not found.'); }
        return (int) $p['n'];
    }

    // ---- creator area ----
    public function mine(Request $r): Response { return Response::json(['quizzes' => $this->svc->list($this->me($r)->userId)]); }

    public function show(Request $r, array $p): Response { return Response::json($this->svc->show($this->me($r)->userId, self::id($p))); }

    public function validate(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['definition' => ['type' => 'any', 'required' => true]]);
        $issues = QuizSchema::validate($in['definition']);
        return Response::json(['valid' => $issues === [], 'issues' => $issues] + ($issues === [] ? ['normalized' => QuizSchema::normalize($in['definition'])] : []));
    }

    public function create(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['definition' => ['type' => 'any', 'required' => true], 'subjectId' => ['type' => 'string', 'uuid' => true], 'topicId' => ['type' => 'string', 'uuid' => true]]);
        return Response::json($this->svc->create($this->me($r), $in['definition'], $in['subjectId'] ?? null, $in['topicId'] ?? null), 201);
    }

    public function saveDraft(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['definition' => ['type' => 'any', 'required' => true]]);
        return Response::json($this->svc->saveDraft($this->me($r), self::id($p), $in['definition']));
    }

    /** The owner's own definition including the key (they wrote it), re-importable. */
    public function export(Request $r, array $p): Response
    {
        $id = self::id($p); $this->svc->show($this->me($r)->userId, $id);
        $v = $this->quizzes->versionRow($id, self::version($p)) ?? throw HttpException::notFound('Version not found.');
        return Response::json($this->quizzes->loadDefinition($v['id']));
    }

    /** What a student would see: no answer key. */
    public function preview(Request $r, array $p): Response
    {
        $id = self::id($p); $this->svc->show($this->me($r)->userId, $id);
        $v = $this->quizzes->versionRow($id, self::version($p)) ?? throw HttpException::notFound('Version not found.');
        $qs = array_map(static fn(array $q): array => ['id' => $q['id'], 'type' => $q['question_type'], 'prompt' => $q['prompt'], 'points' => (int) $q['points'],
            'options' => array_map(static fn(array $o): array => ['id' => $o['id'], 'text' => $o['option_text']], in_array($q['question_type'], \AryaHub\Modules\Quiz\QuizSchema::TEXT_TYPES, true) ? [] : $q['options'])], $this->quizzes->questionRows($v['id']));
        return Response::json(['preview' => ['title' => $v['title'], 'description' => $v['description'], 'published' => $v['published_at'] !== null, 'settings' => $this->quizzes->settings($v['id']), 'questions' => $qs]]);
    }

    public function submit(Request $r, array $p): Response { return Response::json($this->svc->submitForReview($this->me($r), self::id($p))); }
    public function withdraw(Request $r, array $p): Response { $this->svc->withdraw($this->me($r)->userId, self::id($p)); return Response::noContent(); }
    public function archive(Request $r, array $p): Response { $this->svc->archive($this->me($r), self::id($p)); return Response::noContent(); }

    // ---- taking part ----
    public function rate(Request $r, array $p): Response
    {
        $me = $this->me($r)->requireStudent();
        $in = Validator::validate($r->json(), ['rating' => ['type' => 'int', 'required' => true, 'min' => 1, 'max' => 5], 'feedback' => ['type' => 'string', 'max' => 1000, 'nullable' => true]]);
        return Response::json($this->svc->rate($me->userId, self::id($p), $in['rating'], $in['feedback'] ?? null));
    }

    public function report(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['reason' => ['type' => 'string', 'trim' => true, 'required' => true, 'min' => 3, 'max' => 200], 'description' => ['type' => 'string', 'max' => 2000, 'nullable' => true]]);
        return Response::json(['reportId' => $this->svc->report($this->me($r)->userId, self::id($p), $in['reason'], $in['description'] ?? null)], 201);
    }

    public function creator(Request $r, array $p): Response { return Response::json(['creator' => $this->svc->creator(self::id($p), $this->me($r))]); }

    // ---- moderation (admin) ----
    public function queue(Request $r): Response { return Response::json(['queue' => $this->svc->queue()]); }
    public function approve(Request $r, array $p): Response { Validator::validate($r->json(), []); return Response::json($this->svc->approve($this->me($r), self::id($p))); }

    public function reject(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['note' => ['type' => 'string', 'trim' => true, 'required' => true, 'min' => 3, 'max' => 500]]);
        return Response::json($this->svc->reject($this->me($r), self::id($p), $in['note']));
    }

    public function hide(Request $r, array $p): Response { Validator::validate($r->json(), []); $this->svc->hide($this->me($r), self::id($p)); return Response::noContent(); }

    public function publishingSetting(Request $r): Response { return Response::json($this->svc->publishingSetting()); }

    public function setPublishingSetting(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['mode' => ['type' => 'string', 'required' => true, 'enum' => ['review', 'direct']]]);
        $this->svc->setPublishingMode($this->me($r), $in['mode']);
        return Response::json($this->svc->publishingSetting());
    }

    public function reports(Request $r): Response
    {
        $q = Validator::query($r->query, ['status' => ['type' => 'string', 'enum' => ['open', 'reviewing', 'resolved', 'dismissed']]]);
        return Response::json(['reports' => $this->svc->reports($q['status'] ?? null)]);
    }

    public function resolveReport(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['status' => ['type' => 'string', 'required' => true, 'enum' => ['reviewing', 'resolved', 'dismissed']], 'note' => ['type' => 'string', 'max' => 500, 'nullable' => true]]);
        $this->svc->resolveReport($this->me($r), self::id($p), $in['status'], $in['note'] ?? null);
        return Response::noContent();
    }
}
