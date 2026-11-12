<?php
declare(strict_types=1);

namespace AryaHub\Security;

use AryaHub\Core\Crypto;

/**
 * Stateless signed CSRF tokens: base64url(nonce16 || expiry32) . "." . HMAC(secret, binding || payload).
 * `binding` ties a token to something per-visitor (Stage 3 passes the session id) so a token from one session is useless in another.
 * Defence in depth: the Kernel also rejects cross-origin unsafe requests and cookies are SameSite=Lax.
 */
final class Csrf
{
    public function __construct(private readonly string $secret) {}

    public function issue(string $binding = '', int $ttlSeconds = 7200, ?int $now = null): string
    {
        $payload = random_bytes(16) . pack('N', ($now ?? time()) + $ttlSeconds);
        $p = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        return $p . '.' . Crypto::hmac($binding . '|' . $p, $this->secret);
    }

    public function verify(?string $token, string $binding = '', ?int $now = null): bool
    {
        if ($token === null || substr_count($token, '.') !== 1) {
            return false;
        }
        [$p, $sig] = explode('.', $token);
        if (!hash_equals(Crypto::hmac($binding . '|' . $p, $this->secret), $sig)) {
            return false;
        }
        $raw = base64_decode(strtr($p, '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== 20) {
            return false;
        }
        return unpack('N', substr($raw, 16))[1] >= ($now ?? time());
    }
}
