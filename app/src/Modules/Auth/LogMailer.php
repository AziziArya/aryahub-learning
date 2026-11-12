<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Core\Config;
use AryaHub\Core\Logger;

/** Development: appends the link to storage/logs/mail.log. Production: never writes links anywhere. */
final class LogMailer implements Mailer
{
    public function __construct(private readonly Config $config, private readonly Logger $log) {}

    public function sendPasswordReset(string $to, string $link): void
    {
        if ($this->config->isProduction()) {
            $this->log->warn('Password reset requested but mail driver is "log"; nothing was sent.');
            return;
        }
        $dir = $this->config->storagePath() . '/logs';
        if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
        @file_put_contents($dir . '/mail.log', gmdate('c') . " DEV ONLY reset link for $to: $link\n", FILE_APPEND | LOCK_EX);
    }
}
