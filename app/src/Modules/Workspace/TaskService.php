<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Gamification\Gamification;

/** Personal tasks. Private by construction: every query is scoped by user_id, foreign ids look like missing ones. */
final class TaskService
{
    public const MAX_OPEN = 500;
    private const PREFIX = ['assignment' => 'Do: ', 'exam' => 'Prepare for: ', 'resource' => 'Study: ', 'quiz' => 'Practice: '];

    public function __construct(private readonly Database $db, private readonly EventRecorder $events, private readonly Gamification $gam, private readonly SourceGuard $src, private readonly PlannerService $planner) {}

    /** @param array<string, mixed> $t @return array<string, mixed> */
    public static function present(array $t): array
    {
        $open = in_array($t['status'], ['pending', 'in_progress'], true);
        return ['id' => $t['id'], 'title' => $t['title'], 'description' => $t['description'], 'status' => $t['status'], 'priority' => $t['priority'], 'dueAt' => Clock::iso($t['due_at']), 'completedAt' => Clock::iso($t['completed_at']),
            'sourceType' => $t['source_type'], 'sourceId' => $t['source_id'], 'overdue' => $open && $t['due_at'] !== null && $t['due_at'] < Clock::db(), 'createdAt' => Clock::iso($t['created_at']), 'updatedAt' => Clock::iso($t['updated_at'])];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function list(string $uid, ?string $status, ?string $due, ?string $sourceType, int $page, int $size, array $find = []): array
    {
        $now = Clock::db(); $open = "t.status IN ('pending','in_progress')";
        $w = ['t.user_id = ?']; $p = [$uid];   // conditions are assembled here: comparing a bound parameter to a literal breaks under the connection collation
        if ($status === 'open') { $w[] = $open; } elseif ($status !== null) { $w[] = 't.status = ?'; $p[] = $status; }
        if ($sourceType !== null) { $w[] = 't.source_type = ?'; $p[] = $sourceType; }
        if ($due === 'overdue') { $w[] = "$open AND t.due_at < ?"; $p[] = $now; }
        elseif ($due === 'week') { $w[] = "$open AND t.due_at BETWEEN ? AND ?"; array_push($p, $now, Clock::plus('+7 days')); }
        if (($find['q'] ?? '') !== '') { $w[] = "t.title LIKE ? ESCAPE '!'"; $p[] = '%' . strtr($find['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; }
        if (isset($find['priority'])) { $w[] = 't.priority = ?'; $p[] = $find['priority']; }
        if (isset($find['subjectId']) || isset($find['important'])) {
            $this->planner->requireTables();
            if (isset($find['subjectId'])) { $w[] = 't.id IN (SELECT task_id FROM task_plans WHERE subject_id = ?)'; $p[] = $find['subjectId']; }
            if (isset($find['important'])) { $w[] = 't.id IN (SELECT task_id FROM task_plans WHERE important = 1)'; }
        }
        $where = implode(' AND ', $w);
        $total = (int) $this->db->value("SELECT COUNT(*) FROM tasks t WHERE $where", $p);
        $rows = $this->db->all("SELECT t.* FROM tasks t WHERE $where ORDER BY (t.status IN ('completed','cancelled')), (t.due_at IS NULL), t.due_at, t.created_at DESC, t.id LIMIT ? OFFSET ?", [...$p, $size, ($page - 1) * $size]);
        return ['items' => $this->planner->decorate($uid, array_map(self::present(...), $rows)), 'total' => $total];
    }

    /** @return array<string, mixed> */
    private function insert(string $uid, string $title, ?string $desc, string $priority, ?string $dueDb, string $type, ?string $sourceId, array $plan = []): array
    {
        if ((int) $this->db->value("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND status IN ('pending','in_progress')", [$uid]) >= self::MAX_OPEN) {
            throw HttpException::conflict('TOO_MANY_TASKS', 'You have too many open tasks. Finish or cancel some first.');
        }
        $id = Ids::uuidv7(); $now = Clock::db();
        $this->db->transaction(function () use ($id, $uid, $title, $desc, $priority, $dueDb, $type, $sourceId, $now, $plan): void {
            $this->db->exec('INSERT INTO tasks (id, user_id, title, description, priority, due_at, source_type, source_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)', [$id, $uid, mb_substr($title, 0, 200), $desc, $priority, $dueDb, $type, $sourceId, $now, $now]);
            $this->planner->save($uid, $id, $plan);
            $this->events->record($uid, 'task_created', null, 'task', $id, ['sourceType' => $type]);
        });
        return $this->planner->decorate($uid, [self::present($this->db->one('SELECT * FROM tasks WHERE id = ?', [$id]))])[0];
    }

    /** Planning details in a request need the planner tables. @param array<string, mixed> $in @return array<string, mixed> */
    private function plan(array $in): array
    {
        if (!isset($in['plan'])) { return []; }
        $this->planner->requireTables();
        return $this->planner->columns($in['plan']);
    }

    /** @param array<string, mixed> $in validated @return array<string, mixed> */
    public function create(string $uid, array $in): array
    {
        $type = $in['sourceType'] ?? 'manual';
        if ($type === 'manual' && isset($in['sourceId'])) { throw HttpException::validation([['field' => 'sourceId', 'message' => 'A manual task has no source.']]); }
        if ($type !== 'manual') {
            if (!isset($in['sourceId'])) { throw HttpException::validation([['field' => 'sourceId', 'message' => 'Required for this source type.']]); }
            $this->src->resolve($uid, $type, $in['sourceId']);
        }
        return $this->insert($uid, $in['title'], $in['description'] ?? null, $in['priority'] ?? 'normal', isset($in['dueAt']) ? self::date($in['dueAt']) : null, $type, $in['sourceId'] ?? null, $this->plan($in));
    }

    /** Assignment/exam/resource/quiz -> personal task. Idempotent: an open task for the same source is returned instead of duplicated. @return array{task: array<string, mixed>, created: bool} */
    public function fromSource(string $uid, string $type, string $sourceId): array
    {
        $ref = $this->src->resolve($uid, $type, $sourceId);
        $existing = $this->db->one("SELECT * FROM tasks WHERE user_id = ? AND source_type = ? AND source_id = ? AND status IN ('pending','in_progress') LIMIT 1", [$uid, $type, $sourceId]);
        if ($existing !== null) { return ['task' => self::present($existing), 'created' => false]; }
        return ['task' => $this->insert($uid, self::PREFIX[$type] . $ref['title'], null, 'normal', $ref['due'], $type, $sourceId), 'created' => true];
    }

    private static function date(string $iso): string { return Clock::parseIso($iso) ?? throw HttpException::validation([['field' => 'dueAt', 'message' => 'Use an ISO date-time like 2026-11-20T09:00:00Z.']]); }

    /** @param array<string, mixed> $in validated partial @return array<string, mixed> */
    public function update(string $uid, string $id, array $in): array
    {
        $seen = $in['ifUpdatedAt'] ?? null; unset($in['ifUpdatedAt']);
        if ($in === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        $plan = $this->plan($in);
        $this->db->transaction(function () use ($uid, $id, $in, $seen, $plan): void {
            $t = $this->db->one('SELECT * FROM tasks WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $uid]) ?? throw HttpException::notFound('Task not found.');
            if ($seen !== null && $seen !== Clock::iso($t['updated_at'])) { throw HttpException::conflict('EDIT_CONFLICT', 'This task changed since you opened it.'); }
            $set = ['updated_at = ?']; $p = [Clock::db()];
            foreach (['title' => 'title', 'description' => 'description', 'priority' => 'priority'] as $k => $col) { if (array_key_exists($k, $in)) { $set[] = "$col = ?"; $p[] = $in[$k]; } }
            if (array_key_exists('dueAt', $in)) { $set[] = 'due_at = ?'; $p[] = $in['dueAt'] === null ? null : self::date($in['dueAt']); }
            $completing = false;
            if (isset($in['status'])) {
                $set[] = 'status = ?'; $p[] = $in['status'];
                if ($in['status'] === 'completed' && $t['status'] !== 'completed') { $set[] = 'completed_at = ?'; $p[] = Clock::db(); $completing = true; }
                elseif ($in['status'] !== 'completed' && $t['status'] === 'completed') { $set[] = 'completed_at = NULL'; }
            }
            $this->db->exec('UPDATE tasks SET ' . implode(', ', $set) . ' WHERE id = ?', [...$p, $id]);
            $this->planner->save($uid, $id, $plan);
            if ($completing) {
                $this->events->record($uid, 'task_completed', null, 'task', $id, ['sourceType' => $t['source_type']], 'task_completed:' . $id);   // first completion only
                $this->gam->onTaskCompleted($uid, $id);
                $this->planner->repeat($this->db->one('SELECT * FROM tasks WHERE id = ?', [$id]));
            }
        });
        return $this->planner->decorate($uid, [self::present($this->db->one('SELECT * FROM tasks WHERE id = ?', [$id]))])[0];
    }

    public function delete(string $uid, string $id): void
    {
        if ($this->db->exec('DELETE FROM tasks WHERE id = ? AND user_id = ?', [$id, $uid]) === 0) { throw HttpException::notFound('Task not found.'); }
    }
}
