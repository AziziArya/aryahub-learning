<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

/** Student API. Every route is auth=user (set in App); ownership is enforced inside AttemptService. */
final class QuizController
{
    public function __construct(private readonly AttemptService $attempts) {}

    private static function id(array $p, string $k = 'id'): string
    {
        Validator::validate([$k => $p[$k] ?? ''], [$k => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        return $p[$k];
    }

    private function me(Request $r): \AryaHub\Http\Principal { return $r->principal ?? throw HttpException::unauthorized(); }

    public function list(Request $r): Response
    {
        $q = Validator::query($r->query, ['subjectId' => ['type' => 'string', 'uuid' => true], 'type' => ['type' => 'string', 'enum' => ['official', 'community']]]);
        return Response::json(['quizzes' => $this->attempts->listFor($this->me($r), $q['subjectId'] ?? null, $q['type'] ?? null)]);
    }

    public function show(Request $r, array $p): Response { return Response::json(['quiz' => $this->attempts->detailFor($this->me($r), self::id($p))]); }

    public function start(Request $r, array $p): Response { return Response::json(['attempt' => $this->attempts->start($this->me($r)->requireStudent(), self::id($p))], 201); }

    public function history(Request $r, array $p): Response { return Response::json(['attempts' => $this->attempts->history($this->me($r), self::id($p))]); }

    public function attempt(Request $r, array $p): Response { return Response::json(['attempt' => $this->attempts->state($this->me($r), $p['id'] ?? '')]); }

    public function answer(Request $r, array $p): Response
    {
        $me = $this->me($r)->requireStudent();
        $body = $r->json();
        if (!is_array($body) || !array_key_exists('answer', $body) || array_diff(array_keys($body), ['answer', 'visibleMs']) !== []) {
            throw HttpException::validation([['field' => 'answer', 'message' => 'Send {"answer": {...}} (or null to clear), optionally with "visibleMs".']]);
        }
        // visibleMs (optional, research only): milliseconds the question was on screen since its previous save. The server caps it.
        $ms = $body['visibleMs'] ?? null;
        if ($ms !== null && (!is_int($ms) || $ms < 0 || $ms > AnswerHistory::MAX_VISIBLE_MS)) {
            throw HttpException::validation([['field' => 'visibleMs', 'message' => 'Send a whole number of milliseconds from 0 to ' . AnswerHistory::MAX_VISIBLE_MS . '.']]);
        }
        return Response::json($this->attempts->saveAnswer($me, $p['id'] ?? '', self::id($p, 'qid'), $body['answer'], $ms));
    }

    public function submit(Request $r, array $p): Response
    {
        $me = $this->me($r)->requireStudent();
        $body = $r->json();
        $batch = null;
        if ($body !== []) {
            $in = Validator::validate($body, ['answers' => ['type' => 'any']]);
            $batch = $in['answers'] ?? null;
            if ($batch !== null && (!is_array($batch) || ($batch !== [] && array_is_list($batch)))) { throw HttpException::validation([['field' => 'answers', 'message' => 'Send an object of questionId => answer.']]); }
        }
        return Response::json(['result' => $this->attempts->submit($me, $p['id'] ?? '', $batch)]);
    }

    public function result(Request $r, array $p): Response { return Response::json(['result' => $this->attempts->result($this->me($r), $p['id'] ?? '')]); }

    public function abandon(Request $r, array $p): Response
    {
        $this->attempts->abandon($this->me($r), $p['id'] ?? '');
        return Response::noContent();
    }
}
