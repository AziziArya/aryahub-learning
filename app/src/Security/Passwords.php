<?php
declare(strict_types=1);

namespace AryaHub\Security;

/**
 * Argon2id (OWASP minimum profile: 19 MiB, 2 passes) when available, else bcrypt over a SHA-256 pre-hash (bcrypt truncates
 * input at 72 bytes; the pre-hash avoids that). The stored value says which was used, so verification never guesses.
 */
final class Passwords
{
    /** @param array{algo?: string, memory_kib?: int, time_cost?: int, bcrypt_cost?: int} $opt */
    public function __construct(private readonly array $opt = []) {}

    public function hash(string $password): string
    {
        $password = self::normalize($password);
        if (($this->opt['algo'] ?? 'argon2id') === 'argon2id' && defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID, $this->argon());
        }
        return 'bcrypt-sha256$' . password_hash(self::prehash($password), PASSWORD_BCRYPT, ['cost' => $this->opt['bcrypt_cost'] ?? 12]);
    }

    public function verify(string $password, string $stored): bool
    {
        $password = self::normalize($password);
        if (str_starts_with($stored, 'bcrypt-sha256$')) {
            return password_verify(self::prehash($password), substr($stored, 14));
        }
        return password_verify($password, $stored);
    }

    public function needsRehash(string $stored): bool
    {
        if (str_starts_with($stored, 'bcrypt-sha256$') || !defined('PASSWORD_ARGON2ID') || ($this->opt['algo'] ?? 'argon2id') !== 'argon2id') {
            return false;
        }
        return password_needs_rehash($stored, PASSWORD_ARGON2ID, $this->argon());
    }

    /** @return array{memory_cost: int, time_cost: int, threads: int} */
    private function argon(): array
    {
        return ['memory_cost' => $this->opt['memory_kib'] ?? 19456, 'time_cost' => $this->opt['time_cost'] ?? 2, 'threads' => 1];
    }

    private static function prehash(string $p): string { return base64_encode(hash('sha256', $p, true)); }

    private static function normalize(string $p): string
    {
        return class_exists(\Normalizer::class) ? (\Normalizer::normalize($p, \Normalizer::FORM_KC) ?: $p) : $p;   // intl is optional on shared hosting
    }
}
