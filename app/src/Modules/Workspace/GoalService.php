<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Analytics\EventRecorder;

/** Personal goals. Progress is self-reported and therefore NEVER pays XP or badges (use challenges for rewarded targets). */
final class GoalService
{
    public const MAX_GOALS = 50;

    public function __construct(private readonly Database $db, private readonly EventRecorder $events) {}

    /** @param array<string, mixed> $g @return array<string, mixed> */
    private static function present(array $g): array
    {
        $target = (float) $g['target_value']; $cur = (float) $g['current_value'];
        return ['id' => $g['id'], 'title' => $g['title'], 'description' => $g['description'], 'targetValue' => $target, 'currentValue' => $cur, 'unit' => $g['unit'], 'progressPercent' => min(100.0, round($cur / $target * 100, 1)),
            'startAt' => Clock::iso($g['start_at']), 'endAt' => Clock::iso($g['end_at']), 'status' => $g['status'], 'createdAt' => Clock::iso($g['created_at']), 'updatedAt' => Clock::iso($g['updated_at'])];
    }

    /** @return list<array<string, mixed>> */
    public function list(string $uid, ?string $status): array
    {
        $this->db->exec("UPDATE goals SET status = 'expired', updated_at = ? WHERE user_id = ? AND status = 'active' AND end_at IS NOT NULL AND end_at < ?", [Clock::db(), $uid, Clock::db()]);
        return array_map(self::present(...), $this->db->all('SELECT * FROM goals WHERE user_id = ? AND (? IS NULL OR status = ?) ORDER BY (status <> ?), end_at IS NULL, end_at, created_at DESC LIMIT 200', [$uid, $status, $status, 'active']));
    }

    private static function date(mixed $v, string $f): ?string
    {
        return $v === null ? null : (is_string($v) ? (Clock::parseIso($v) ?? throw HttpException::validation([['field' => $f, 'message' => 'Use an ISO date-time.']])) : throw HttpException::validation([['field' => $f, 'message' => 'Use an ISO date-time.']]));
    }

    /** @param array<string, mixed> $in validated (numbers still unchecked) @return array<string, mixed> */
    public function create(string $uid, array $in): array
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM goals WHERE user_id = ?', [$uid]) >= self::MAX_GOALS) { throw HttpException::conflict('TOO_MANY_GOALS', 'Goal limit reached.'); }
        $target = $this->num($in['targetValue'], 'targetValue', 0.01, 1000000); $cur = isset($in['currentValue']) ? $this->num($in['currentValue'], 'currentValue', 0, 1000000) : 0.0;
        $start = self::date($in['startAt'] ?? null, 'startAt'); $end = self::date($in['endAt'] ?? null, 'endAt');
        if ($start !== null && $end !== null && $end <= $start) { throw HttpException::validation([['field' => 'endAt', 'message' => 'Must be after startAt.']]); }
        $id = Ids::uuidv7(); $now = Clock::db();
        $this->db->transaction(function () use ($id, $uid, $in, $target, $cur, $start, $end, $now): void {
            $this->db->exec('INSERT INTO goals (id, user_id, title, description, target_value, current_value, unit, start_at, end_at, status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$id, $uid, $in['title'], $in['description'] ?? null, $target, min($cur, $target), $in['unit'] ?? null, $start, $end, $cur >= $target ? 'completed' : 'active', $now, $now]);
            $this->events->record($uid, 'goal_created', null, 'goal', $id);
        });
        return self::present($this->db->one('SELECT * FROM goals WHERE id = ?', [$id]));
    }

    private function num(mixed $v, string $f, float $min, float $max): float
    {
        if ((!is_int($v) && !is_float($v)) || $v < $min || $v > $max) { throw HttpException::validation([['field' => $f, 'message' => "Must be a number from $min to $max."]]); }
        return (float) $v;
    }

    /** @param array<string, mixed> $in validated partial @return array<string, mixed> */
    public function update(string $uid, string $id, array $in): array
    {
        if ($in === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        $this->db->transaction(function () use ($uid, $id, $in): void {
            $g = $this->db->one('SELECT * FROM goals WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $uid]) ?? throw HttpException::notFound('Goal not found.');
            $target = isset($in['targetValue']) ? $this->num($in['targetValue'], 'targetValue', 0.01, 1000000) : (float) $g['target_value'];
            $cur = isset($in['currentValue']) ? $this->num($in['currentValue'], 'currentValue', 0, 1000000) : (float) $g['current_value'];
            $cur = min($cur, $target);
            $status = $in['status'] ?? $g['status'];
            if ($status === 'active' && $cur >= $target) { $status = 'completed'; }
            if (!isset($in['status']) && $g['status'] === 'completed' && $cur < $target) { $status = 'active'; }
            $start = array_key_exists('startAt', $in) ? self::date($in['startAt'], 'startAt') : $g['start_at']; $end = array_key_exists('endAt', $in) ? self::date($in['endAt'], 'endAt') : $g['end_at'];
            if ($start !== null && $end !== null && $end <= $start) { throw HttpException::validation([['field' => 'endAt', 'message' => 'Must be after startAt.']]); }
            $this->db->exec('UPDATE goals SET title = ?, description = ?, target_value = ?, current_value = ?, unit = ?, start_at = ?, end_at = ?, status = ?, updated_at = ? WHERE id = ?',
                [$in['title'] ?? $g['title'], array_key_exists('description', $in) ? $in['description'] : $g['description'], $target, $cur, array_key_exists('unit', $in) ? $in['unit'] : $g['unit'], $start, $end, $status, Clock::db(), $id]);
        });
        return self::present($this->db->one('SELECT * FROM goals WHERE id = ?', [$id]));
    }

    public function delete(string $uid, string $id): void
    {
        if ($this->db->exec('DELETE FROM goals WHERE id = ? AND user_id = ?', [$id, $uid]) === 0) { throw HttpException::notFound('Goal not found.'); }
    }
}
