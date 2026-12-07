<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

use AryaHub\Http\ApiController;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;
use AryaHub\Modules\Community\CommunityService;

/**
 * "Make a quiz with a chatbot": the person copies a prompt, pastes the answer back, previews and saves it. The platform calls
 * no AI service. check() stores nothing; save() keeps only the final, validated quiz.
 */
final class QuizAiController extends ApiController
{
    public function __construct(private readonly QuizService $quizzes, private readonly CommunityService $community) {}

    public function info(Request $r): Response
    {
        $me = $this->me($r);
        return Response::json(['schema' => QuizImport::SCHEMA, 'maxQuestions' => QuizImport::MAX_QUESTIONS, 'maxBytes' => QuizImport::MAX_BYTES,
            'publishing' => $me->isAdmin() ? 'official' : $this->community->publishingMode()]);
    }

    public function check(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['text' => ['type' => 'string', 'required' => true, 'max' => QuizImport::MAX_BYTES]]);
        $parsed = QuizImport::parse($in['text']);
        if ($parsed['data'] === null) { return Response::json(['valid' => false, 'errors' => [['question' => null, 'code' => $parsed['error'], 'value' => null]], 'quiz' => null]); }
        $res = QuizImport::check($parsed['data']);
        return Response::json(['valid' => $res['quiz'] !== null, 'errors' => $res['errors'], 'quiz' => $res['quiz']]);
    }

    public function save(Request $r): Response
    {
        $me = $this->me($r);
        $in = Validator::validate($r->json(), ['quiz' => ['type' => 'any', 'required' => true], 'publish' => ['type' => 'bool']]);
        if (!is_array($in['quiz']) || strlen((string) json_encode($in['quiz'], JSON_UNESCAPED_UNICODE)) > QuizImport::MAX_BYTES) { throw HttpException::validation([['field' => 'quiz', 'message' => 'Send one quiz object.']]); }
        $res = QuizImport::check($in['quiz']);
        if ($res['quiz'] === null) { throw HttpException::validation(array_map(static fn(array $e): array => ['field' => $e['question'] === null ? 'quiz' : 'questions[' . ($e['question'] - 1) . ']', 'message' => $e['code']], $res['errors'])); }
        $def = QuizImport::toDefinition($res['quiz']);
        if (!$me->isAdmin()) { return Response::json($this->community->importForStudent($me, $def), 201); }
        // The administrator's quiz is official: a draft, or published for everyone right away.
        $made = $this->quizzes->create($me, 'official', $def);
        $publish = $in['publish'] ?? false;
        if ($publish) { $this->quizzes->publish($made['quizId'], $me); }
        return Response::json(['quizId' => $made['quizId'], 'status' => $publish ? 'published' : 'draft', 'access' => 'official'], 201);
    }

    /** One quiz as aryahub.quiz.v1, answers included (administrator only; enforced by the route). */
    public function export(Request $r, array $p): Response
    {
        $id = self::id($p);
        $quiz = $this->quizzes->find($id) ?? throw HttpException::notFound('Quiz not found.');
        $vid = $quiz['current_version_id'] ?? ($this->quizzes->versions($id)[0]['id'] ?? throw HttpException::notFound('Version not found.'));
        return Response::json(['quiz' => QuizImport::fromDefinition($this->quizzes->loadDefinition($vid))]);
    }
}
