<?php
declare(strict_types=1);

namespace AryaHub\Modules\Community;

use AryaHub\Http\ApiController;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class GroupController extends ApiController
{
    public function __construct(private readonly GroupService $svc, private readonly SearchService $search) {}

    public function mine(Request $r): Response { return Response::json($this->svc->mine($this->me($r)->userId)); }

    public function create(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['name' => ['type' => 'string', 'required' => true, 'trim' => true, 'min' => 2, 'max' => 60]]);
        return Response::json($this->svc->create($this->me($r)->userId, $in['name']), 201);
    }

    public function join(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['code' => ['type' => 'string', 'required' => true, 'min' => 4, 'max' => 20]]);
        return Response::json($this->svc->join($this->me($r)->userId, $in['code']));
    }

    public function show(Request $r, array $p): Response { return Response::json(['group' => $this->svc->detail($this->me($r), self::id($p))]); }
    public function leave(Request $r, array $p): Response { $this->svc->leave($this->me($r)->userId, self::id($p)); return Response::noContent(); }
    public function delete(Request $r, array $p): Response { $this->svc->delete($this->me($r)->userId, self::id($p)); return Response::noContent(); }
    public function removeMember(Request $r, array $p): Response { $this->svc->removeMember($this->me($r)->userId, self::id($p), self::id($p, 'userId')); return Response::noContent(); }

    public function addQuiz(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['quizId' => ['type' => 'string', 'required' => true, 'uuid' => true]]);
        $this->svc->addQuiz($this->me($r)->userId, self::id($p), $in['quizId']);
        return Response::noContent();
    }

    public function removeQuiz(Request $r, array $p): Response { $this->svc->removeQuiz($this->me($r)->userId, self::id($p), self::id($p, 'quizId')); return Response::noContent(); }

    public function weekly(Request $r): Response { return Response::json($this->svc->weekly($this->me($r))); }

    public function search(Request $r): Response
    {
        $q = Validator::query($r->query, ['q' => ['type' => 'string', 'required' => true, 'trim' => true, 'min' => 2, 'max' => 100]]);
        return Response::json($this->search->search($this->me($r)->userId, $q['q']));
    }

    public function adminGroups(Request $r): Response { return Response::json($this->svc->adminList()); }
    public function adminDeleteGroup(Request $r, array $p): Response { $this->svc->adminDelete($this->me($r), self::id($p)); return Response::noContent(); }
    public function adminWeekly(Request $r): Response { return Response::json($this->svc->weeklyList()); }

    public function adminCreateWeekly(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['quizId' => ['type' => 'string', 'required' => true, 'uuid' => true], 'startAt' => ['type' => 'string', 'required' => true, 'max' => 40], 'endAt' => ['type' => 'string', 'required' => true, 'max' => 40]]);
        return Response::json($this->svc->weeklyCreate($this->me($r), $in['quizId'], $in['startAt'], $in['endAt']), 201);
    }

    public function adminDeleteWeekly(Request $r, array $p): Response { $this->svc->weeklyDelete($this->me($r), self::id($p)); return Response::noContent(); }
}
