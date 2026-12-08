<?php
declare(strict_types=1);

namespace AryaHub\Modules\Study;

use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class StudyController
{
    public function __construct(private readonly StudyService $study, private readonly StudyWorld $world) {}

    private function me(Request $r): Principal { return $r->principal ?? throw HttpException::unauthorized(); }

    private static function id(array $p): string
    {
        Validator::validate(['id' => $p['id'] ?? ''], ['id' => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        return $p['id'];
    }

    public function show(Request $r): Response
    {
        $me = $this->me($r);
        return Response::json($this->study->state($me->userId, $me->isAdmin()));
    }

    public function settings(Request $r): Response
    {
        $rules = [];
        foreach (StudyService::SETTINGS as $k => $allowed) { $rules[$k] = ['type' => 'string', 'enum' => $allowed]; }
        foreach (StudyService::FLAGS as $k => $_) { $rules[$k] = ['type' => 'bool']; }
        foreach (StudyService::NUMBERS as $k => [$min, $max]) { $rules[$k] = ['type' => 'int', 'min' => $min, 'max' => $max]; }
        $me = $this->me($r);
        return Response::json(['settings' => $this->study->saveSettings($me->userId, Validator::validate($r->json(), $rules), $me->isAdmin())]);
    }

    public function start(Request $r): Response
    {
        $uuid = ['type' => 'string', 'uuid' => true];
        $in = Validator::validate($r->json(), [
            'rhythm' => ['type' => 'string', 'required' => true, 'enum' => StudyService::SETTINGS['rhythm']],
            'minutes' => ['type' => 'int', 'min' => StudyService::NUMBERS['focusMinutes'][0], 'max' => StudyService::NUMBERS['focusMinutes'][1]],
            'breakMinutes' => ['type' => 'int', 'min' => StudyService::NUMBERS['breakMinutes'][0], 'max' => StudyService::NUMBERS['breakMinutes'][1]],
            'intention' => ['type' => 'string', 'max' => 140], 'mood' => ['type' => 'string', 'enum' => StudyService::MOODS],
            'subjectId' => $uuid, 'taskId' => $uuid, 'assignmentId' => $uuid,
        ]);
        $me = $this->me($r);
        return Response::json($this->study->start($me->userId, $in, $me->isAdmin()), 201);
    }

    public function summary(Request $r, array $p): Response { return Response::json(['summary' => $this->study->summary($this->me($r)->userId, self::id($p))]); }

    public function reflect(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['reflection' => ['type' => 'int', 'required' => true, 'min' => 1, 'max' => 5]]);
        $this->study->reflect($this->me($r)->userId, self::id($p), $in['reflection']);
        return Response::json(['saved' => true]);
    }

    public function progress(Request $r): Response { return Response::json($this->study->progress($this->me($r)->userId)); }

    public function presence(Request $r): Response
    {
        Validator::validate($r->json(), []);
        return Response::json($this->study->together($this->me($r)->userId));
    }

    public function garden(Request $r): Response { return Response::json($this->world->garden($this->me($r)->userId)); }

    public function mixes(Request $r): Response { return Response::json($this->world->mixes($this->me($r)->userId)); }

    public function saveMix(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['name' => ['type' => 'string', 'required' => true, 'max' => 40], 'levels' => ['type' => 'any', 'required' => true]]);
        return Response::json($this->world->saveMix($this->me($r)->userId, $in['name'], $in['levels']));
    }

    public function deleteMix(Request $r, array $p): Response { return Response::json($this->world->deleteMix($this->me($r)->userId, self::id($p))); }
}
