<?php
declare(strict_types=1);

namespace AryaHub\Core;

/** Token and hashing primitives. (Password hashing arrives with authentication in Stage 3.) */
final class Crypto
{
    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function sha256(string $v): string { return hash('sha256', $v); }

    public static function hmac(string $v, string $key): string { return hash_hmac('sha256', $v, $key); }
}
