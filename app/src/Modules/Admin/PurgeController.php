<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class PurgeController
{
    public function __construct(private readonly ContentPurge $purge) {}

    private static function input(Request $r, array $extra = []): array
    {
        $in = Validator::validate($r->json(), ['entity' => ['type' => 'string', 'required' => true, 'enum' => ContentPurge::ENTITIES], 'ids' => ['type' => 'any', 'required' => true]] + $extra);
        $in['ids'] = ContentPurge::ids($in['ids']);
        return $in;
    }

    public function preview(Request $r): Response
    {
        $in = self::input($r);
        return Response::json($this->purge->preview($in['entity'], $in['ids']));
    }

    public function delete(Request $r): Response
    {
        $actor = $r->principal ?? throw HttpException::unauthorized();
        $in = self::input($r, ['confirm' => ['type' => 'string', 'max' => 250]]);
        return Response::json(['deleted' => $this->purge->delete($actor->userId, $in['entity'], $in['ids'], $in['confirm'] ?? '')]);
    }
}
