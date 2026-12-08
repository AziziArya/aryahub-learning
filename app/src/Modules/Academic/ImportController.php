<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class ImportController
{
    public function __construct(private readonly ImportService $imports) {}

    public function run(Request $r): Response
    {
        $in = Validator::validate($r->json(), [
            'entity' => ['type' => 'string', 'enum' => ImportService::ENTITIES, 'nullable' => true],
            'text' => ['type' => 'string', 'required' => true, 'min' => 1, 'max' => ImportService::MAX_BYTES],
            'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
            'onlyValid' => ['type' => 'bool'], 'dryRun' => ['type' => 'bool'],
        ]);
        return Response::json($this->imports->run($r->principal ?? throw HttpException::unauthorized(), $in['entity'] ?? null, $in['text'],
            $in['status'] ?? 'draft', $in['onlyValid'] ?? false, $in['dryRun'] ?? true));
    }

    public function template(Request $r, array $p): Response
    {
        $entity = $p['entity'] ?? '';
        if (!in_array($entity, ImportService::ENTITIES, true)) { throw HttpException::notFound('Not found.'); }
        $res = Response::download(static function (callable $write) use ($entity): void { $write(ImportService::template($entity)); }, 'text/csv; charset=utf-8');
        $res->headers['Content-Disposition'] = 'attachment; filename="' . $entity . '-sample.csv"';
        return $res;
    }
}
