<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Core\Config;
use AryaHub\Core\Logger;

interface Mailer
{
    public function sendPasswordReset(string $to, string $link): void;
}
