<?php
declare(strict_types=1);

namespace AryaHub\Security;

use AryaHub\Core\Clock;
use AryaHub\Core\Config;
use AryaHub\Core\Crypto;
use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;
use AryaHub\Http\HttpException;

/** Fixed-window counter in MariaDB. The bucket is an HMAC of rule+IP, so no raw IP address is stored. */
final class RateLimiter
{
    public function __construct(private readonly Database $db, private readonly Config $config) {}

    public function hit(string $rule, string $ip, int $max, int $windowSeconds): void
    {
        if (!$this->config->rateLimitEnabled()) { return; }
        $now = Clock::now()->getTimestamp();
        $start = $now - ($now % $windowSeconds);
        $bucket = Crypto::hmac($rule . '|' . $ip, $this->config->secret());
        $windowStart = gmdate('Y-m-d H:i:s', $start);
        try {
            $this->db->exec('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', [$bucket, $windowStart]);
            $hits = (int) $this->db->value('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $windowStart]);
        } catch (DatabaseException $e) {
            if ($e->isMissingTable()) {
                return;   // before the first migration there is no table; /setup has its own file-based throttle
            }
            throw $e;
        }
        if ($hits > $max) {
            throw new HttpException(429, 'RATE_LIMITED', 'Too many requests. Wait a moment and try again.', null, ['Retry-After' => (string) max(1, $start + $windowSeconds - $now)]);
        }
    }

    public function purge(): void
    {
        $this->db->exec('DELETE FROM rate_limits WHERE window_start < ?', [gmdate('Y-m-d H:i:s', Clock::now()->getTimestamp() - 86400)]);
    }
}
