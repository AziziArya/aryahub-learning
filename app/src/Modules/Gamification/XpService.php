<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Modules\Analytics\EventRecorder;

/**
 * The XP ledger is append-only and server-authoritative. `idempotency_key` (UNIQUE) makes a retried or replayed action pay once;
 * `dailyCap` bounds what one source type can pay per UTC day, so repeated trivial actions cannot inflate XP.
 * Only student accounts earn: the administrator's actions pay nothing (points stored earlier stay).
 */
final class XpService
{
    public function __construct(private readonly Database $db, private readonly EventRecorder $events) {}

    /** @return int XP actually granted (0 = duplicate, cap reached, or non-positive) */
    public function award(string $userId, int $amount, string $sourceType, ?string $sourceId, string $reason, string $key, ?int $dailyCap = null): int
    {
        if ($amount <= 0 || $this->db->value("SELECT 1 FROM users WHERE id = ? AND role = 'admin'", [$userId]) !== null) { return 0; }
        if ($dailyCap !== null) {
            $used = (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM xp_events WHERE user_id = ? AND source_type = ? AND created_at >= ?', [$userId, $sourceType, Clock::db(Clock::now()->setTime(0, 0))]);
            $amount = min($amount, $dailyCap - $used);
            if ($amount <= 0) { return 0; }
        }
        $n = $this->db->exec('INSERT INTO xp_events (id, user_id, amount, source_type, source_id, reason, idempotency_key, created_at) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id = id',
            [Ids::uuidv7(), $userId, $amount, $sourceType, $sourceId, $reason, $key, Clock::db()]);
        if ($n !== 1) { return 0; }
        $this->events->record($userId, 'xp_awarded', null, 'xp', $sourceId, ['amount' => $amount, 'reason' => $reason, 'source' => $sourceType], 'xp_awarded:' . $key);
        return $amount;
    }

    public function total(string $userId): int { return (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM xp_events WHERE user_id = ?', [$userId]); }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function history(string $userId, int $page, int $size): array
    {
        $rows = $this->db->all('SELECT amount, source_type, reason, created_at FROM xp_events WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?', [$userId, $size, ($page - 1) * $size]);
        return ['items' => array_map(static fn(array $r): array => ['amount' => (int) $r['amount'], 'source' => $r['source_type'], 'reason' => $r['reason'], 'at' => Clock::iso($r['created_at'])], $rows),
                'total' => (int) $this->db->value('SELECT COUNT(*) FROM xp_events WHERE user_id = ?', [$userId])];
    }
}
