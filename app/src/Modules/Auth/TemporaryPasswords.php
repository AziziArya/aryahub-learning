<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;

/** The temporary_passwords table (migration 012). Until the migration is listed, every method behaves as if no row existed. */
final class TemporaryPasswords
{
    public const MIGRATION = '012_temporary_passwords.sql';
    public const HOURS = 72;
    private const LENGTH = 14;
    /** No characters that look alike (0 O o, 1 l I i). */
    public const ALPHABET = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private ?bool $enabled = null;

    public function __construct(private readonly Database $db) {}

    public function available(): bool
    {
        return $this->enabled ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    /** @return array{expired: bool, expiresAt: string}|null null when the account has a normal password */
    public function state(string $userId): ?array
    {
        if (!$this->available()) { return null; }
        $expires = $this->db->value('SELECT expires_at FROM temporary_passwords WHERE user_id = ?', [$userId]);
        return $expires === null ? null : ['expired' => (string) $expires <= Clock::db(), 'expiresAt' => (string) Clock::iso((string) $expires)];
    }

    /** Marks the account's current password as temporary. @return string ISO time at which it stops working */
    public function mark(string $userId): string
    {
        $now = Clock::db();
        $expires = Clock::plus('+' . self::HOURS . ' hours', $now);
        $this->db->exec('INSERT INTO temporary_passwords (user_id, expires_at, created_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE expires_at = VALUES(expires_at), created_at = VALUES(created_at)',
            [$userId, $expires, $now]);
        return (string) Clock::iso($expires);
    }

    public function clear(string $userId): void
    {
        if ($this->available()) { $this->db->exec('DELETE FROM temporary_passwords WHERE user_id = ?', [$userId]); }
    }

    public static function generate(): string
    {
        $out = '';
        for ($i = 0; $i < self::LENGTH; $i++) { $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)]; }
        return $out;
    }
}
