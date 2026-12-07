<?php
declare(strict_types=1);

namespace AryaHub\Modules\Review;

use AryaHub\Http\ApiController;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

/** Student routes: everything is scoped to the signed-in user. */
final class ReviewController extends ApiController
{
    public function __construct(private readonly ReviewService $svc) {}

    public function today(Request $r): Response { return Response::json($this->svc->today($this->me($r))); }

    public function deck(Request $r): Response
    {
        $q = Validator::query($r->query, ['scope' => ['type' => 'string', 'enum' => ['due', 'all', 'quiz']], 'quizId' => ['type' => 'string', 'uuid' => true], 'subjectId' => ['type' => 'string', 'uuid' => true]]);
        return Response::json($this->svc->deck($this->me($r), $q['scope'] ?? 'due', $q['quizId'] ?? null, $q['subjectId'] ?? null));
    }

    public function answer(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['questionId' => ['type' => 'string', 'required' => true, 'uuid' => true], 'known' => ['type' => 'bool', 'required' => true]]);
        return Response::json($this->svc->answer($this->me($r), $in['questionId'], $in['known']));
    }

    public function settings(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['enabled' => ['type' => 'bool', 'required' => true], 'dailyCap' => ['type' => 'int', 'required' => true, 'min' => 5, 'max' => 100]]);
        $this->svc->setPrefs($this->me($r)->userId, $in['enabled'], $in['dailyCap']);
        return Response::json($this->svc->summary($this->me($r)));
    }

    public function remove(Request $r, array $p): Response { $this->svc->remove($this->me($r)->userId, self::id($p)); return Response::noContent(); }
}
