<?php
declare(strict_types=1);

namespace AryaHub\Core;

use AryaHub\Database\Database;
use AryaHub\Http\HttpException;

/** Choices the administrator makes inside the app (table app_settings, migration 013). Before the migration every value is its default. */
final class Settings
{
    public const MIGRATION = '013_app_settings.sql';
    private ?bool $available = null;

    public function __construct(private readonly Database $db) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    public function get(string $name, string $default): string
    {
        return $this->available() ? (string) ($this->db->value('SELECT value FROM app_settings WHERE name = ?', [$name]) ?? $default) : $default;
    }

    public function set(string $name, string $value): void
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'Run the database migration first.'); }
        $this->db->exec('INSERT INTO app_settings (name, value, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)', [$name, $value, Clock::db()]);
    }
}
