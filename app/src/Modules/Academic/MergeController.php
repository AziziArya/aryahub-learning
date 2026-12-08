<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class MergeController
{
    public function __construct(private readonly SubjectDirectory $directory) {}

    public function run(Request $r, array $p): Response
    {
        $actor = $r->principal ?? throw HttpException::unauthorized();
        $uuid = ['type' => 'string', 'uuid' => true, 'required' => true];
        Validator::validate(['id' => $p['id'] ?? ''], ['id' => $uuid]);
        $in = Validator::validate($r->json(), ['intoId' => $uuid]);
        $this->directory->merge($actor->userId, $p['id'], $in['intoId']);
        return Response::json(['merged' => true]);
    }
}
