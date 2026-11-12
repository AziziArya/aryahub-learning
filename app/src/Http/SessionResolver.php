<?php
declare(strict_types=1);

namespace AryaHub\Http;

/** Seam between the HTTP pipeline and authentication. Stage 2 ships only the null resolver; Stage 3 adds DB sessions. */
interface SessionResolver
{
    public function resolve(Request $req): ?Principal;
}
