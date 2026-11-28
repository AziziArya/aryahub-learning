<?php
declare(strict_types=1);

namespace AryaHub\Modules\Analytics;

use AryaHub\Http\ApiController;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

/** Admin-only, read-only. Aggregates only: no user id, name or email is ever returned. */
final class AnalyticsController extends ApiController
{
    public function __construct(private readonly OverviewService $svc) {}

    public function overview(Request $r): Response
    {
        $q = Validator::query($r->query, ['days' => ['type' => 'int', 'min' => 1, 'max' => OverviewService::MAX_DAYS]]);
        return Response::json(['overview' => $this->svc->overview($q['days'] ?? OverviewService::DEFAULT_DAYS)]);
    }
}
