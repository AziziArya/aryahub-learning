<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class AcademicController
{
    public function __construct(private readonly AcademicService $svc) {}

    private function me(Request $r): Principal { return $r->principal ?? throw HttpException::unauthorized(); }

    private static function id(array $p): string
    {
        Validator::validate(['id' => $p['id'] ?? ''], ['id' => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        return $p['id'];
    }

    public function subjects(): Response { return Response::json(['subjects' => $this->svc->subjects()]); }

    public function assignments(Request $r): Response
    {
        $q = Validator::query($r->query, ['filter' => ['type' => 'string', 'enum' => ['all', 'open', 'completed']], 'page' => ['type' => 'int', 'min' => 1], 'pageSize' => ['type' => 'int', 'min' => 1, 'max' => 100]]);
        $page = $q['page'] ?? 1; $size = $q['pageSize'] ?? 25;
        $res = $this->svc->assignments($this->me($r), $q['filter'] ?? 'all', $page, $size);
        return Response::json(['assignments' => $res['items'], 'total' => $res['total'], 'page' => $page, 'pageSize' => $size]);
    }

    public function assignment(Request $r, array $p): Response { return Response::json(['assignment' => $this->svc->assignment($this->me($r), self::id($p))]); }

    public function setState(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['status' => ['type' => 'string', 'required' => true, 'enum' => ['not_started', 'in_progress', 'completed']]]);
        return Response::json(['assignment' => $this->svc->setAssignmentState($this->me($r), self::id($p), $in['status'])]);
    }

    public function exams(Request $r): Response
    {
        $q = Validator::query($r->query, ['when' => ['type' => 'string', 'enum' => ['upcoming', 'past', 'all']]]);
        return Response::json(['exams' => $this->svc->exams($this->me($r), $q['when'] ?? 'upcoming')]);
    }

    public function exam(Request $r, array $p): Response { return Response::json(['exam' => $this->svc->exam($this->me($r), self::id($p))]); }

    public function resources(Request $r): Response
    {
        $q = Validator::query($r->query, ['subjectId' => ['type' => 'string', 'uuid' => true], 'type' => ['type' => 'string', 'enum' => ['pdf', 'presentation', 'document', 'image', 'link', 'text', 'other']], 'q' => ['type' => 'string', 'max' => 100]]);
        return Response::json(['resources' => $this->svc->resources($this->me($r), $q['subjectId'] ?? null, $q['type'] ?? null, $q['q'] ?? null)]);
    }

    public function resource(Request $r, array $p): Response { return Response::json(['resource' => $this->svc->resource($this->me($r), self::id($p))]); }

    public function dashboard(Request $r): Response { return Response::json(['dashboard' => $this->svc->dashboard($this->me($r))]); }
}
