<?php
declare(strict_types=1);

namespace AryaHub\Modules\Audit;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Core\Ids;

final class AuditLog
{
    public const SECURITY_EVENTS = [
        'login_failed', 'login_blocked', 'device_flagged', 'device_revoked', 'device_restored',
        'password_changed', 'password_reset_requested', 'password_reset_completed', 'session_revoked',
    ];

    public function __construct(private readonly Database $db) {}

    /** Administrative actions (distinct from learning analytics). @param array<string, mixed> $meta */
    public function audit(?string $actorId, string $action, string $entityType, ?string $entityId = null, array $meta = []): void
    {
        $this->db->exec('INSERT INTO audit_log (id, actor_user_id, action, entity_type, entity_id, metadata, created_at) VALUES (?,?,?,?,?,?,?)',
            [Ids::uuidv7(), $actorId, $action, $entityType, $entityId, self::json($meta), Clock::db()]);
    }

    /** Security data never stores IP addresses or attempted emails (privacy by design). @param array<string, mixed> $meta */
    public function security(?string $userId, string $type, ?string $deviceId = null, array $meta = []): void
    {
        if (!in_array($type, self::SECURITY_EVENTS, true)) {
            throw new \LogicException("Unknown security event $type");
        }
        $this->db->exec('INSERT INTO security_events (id, user_id, device_id, event_type, metadata, created_at) VALUES (?,?,?,?,?,?)',
            [Ids::uuidv7(), $userId, $deviceId, $type, self::json($meta), Clock::db()]);
    }

    /** @param array<string, mixed> $m */
    private static function json(array $m): string { return $m === [] ? '{}' : json_encode($m, JSON_THROW_ON_ERROR); }
}
