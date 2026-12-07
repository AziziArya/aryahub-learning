<?php
declare(strict_types=1);

namespace AryaHub\Http;

/** Nobody is ever authenticated. With this resolver every non-public route answers 401, which is the safe default. */
final class NullSessionResolver implements SessionResolver
{
    public function resolve(Request $req): ?Principal { return null; }

    public function refusal(Request $req): HttpException { return HttpException::unauthorized(); }
}
