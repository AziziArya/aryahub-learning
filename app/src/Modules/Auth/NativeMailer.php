<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Core\Config;
use AryaHub\Core\Logger;

/** PHP mail(): works on typical cPanel hosts (local MTA). Deliverability needs SPF/DKIM for the sending domain. */
final class NativeMailer implements Mailer
{
    public function __construct(private readonly Config $config, private readonly Logger $log) {}

    public function sendPasswordReset(string $to, string $link): void
    {
        $m = $this->config->mail();
        $from = (string) ($m['from_address'] ?? '');
        // Header-injection guard: addresses come from validated input, but refuse CR/LF regardless.
        if ($from === '' || preg_match('/[\r\n]/', $to . $from) || !filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $this->log->error('Password reset mail not sent: invalid sender or recipient configuration.');
            return;
        }
        $name = preg_replace('/[\r\n"]/', '', (string) ($m['from_name'] ?? 'AryaHub Learning'));
        $headers = [
            'From: ' . mb_encode_mimeheader((string) $name, 'UTF-8') . " <$from>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
        ];
        $body = "Someone asked to reset the password for your AryaHub Learning account.\r\n\r\nUse this link within 60 minutes:\r\n$link\r\n\r\nIf this was not you, ignore this email. Your password stays the same.\r\n";
        if (!@mail($to, mb_encode_mimeheader('Reset your AryaHub Learning password', 'UTF-8'), $body, implode("\r\n", $headers))) {
            $this->log->error('mail() returned false for a password reset.');
        }
    }
}
