<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Academic\AcademicService;

/**
 * The planning side of tasks (tables from migration 015; without it tasks behave exactly as before). A day is a Tehran calendar
 * day written 'YYYY-MM-DD'. Time actually spent is never typed in: it is the server-measured focus time of the task.
 */
final class PlannerService
{
    public const MIGRATION = '015_planner.sql';
    public const DEFAULT_MINUTES = 120;
    public const MAX_TEMPLATES = 20;
    public const SESSION_MINUTES = 30;
    private const ZONE = 'Asia/Tehran';

    private ?bool $available = null;

    public function __construct(private readonly Database $db) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    public function requireTables(): void
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'Run the database migration first.'); }
    }

    public static function today(): string { return Clock::now()->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d'); }

    public static function addDays(string $day, int $n): string { return (new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->modify("$n days")->format('Y-m-d'); }

    /** UTC database time of the Tehran midnight that starts the day. */
    private static function startOf(string $day): string { return Clock::db((new \DateTimeImmutable($day, new \DateTimeZone(self::ZONE)))->setTimezone(new \DateTimeZone('UTC'))); }

    private static function tehranDay(string $dbTime): string { return (new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d'); }

    public static function day(mixed $v, string $field): string
    {
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw HttpException::validation([['field' => $field, 'message' => 'Use a date like 2026-12-07.']]);
        }
        return $v;
    }

    /** 'daily', 'weekly' or 'days:0,3' (0 = Sunday). The first day after both `from` and today that the rule hits. */
    public static function nextDay(string $rule, string $from): string
    {
        $floor = max($from, self::today());
        if ($rule === 'weekly') {
            for ($d = self::addDays($from, 7); $d <= $floor; $d = self::addDays($d, 7)) {}
            return $d;
        }
        $days = $rule === 'daily' ? range(0, 6) : array_map('intval', explode(',', substr($rule, 5)));
        for ($d = self::addDays($floor, 1); !in_array((int) (new \DateTimeImmutable($d))->format('w'), $days, true); $d = self::addDays($d, 1)) {}
        return $d;
    }

    /** Validates a partial plan object. @return array<string, mixed> column => value */
    public function columns(mixed $plan): array
    {
        $fail = static fn(string $f, string $m): HttpException => HttpException::validation([['field' => "plan.$f", 'message' => $m]]);
        if (!is_array($plan) || ($plan !== [] && array_is_list($plan))) { throw $fail('', 'Must be an object.'); }
        $unknown = array_diff(array_keys($plan), ['plannedDate', 'estimateMinutes', 'blockStart', 'blockEnd', 'subjectId', 'checklist', 'important', 'repeat']);
        if ($unknown !== []) { throw $fail((string) reset($unknown), 'Unknown field.'); }
        $out = [];
        if (array_key_exists('plannedDate', $plan)) { $out['planned_date'] = $plan['plannedDate'] === null ? null : self::day($plan['plannedDate'], 'plan.plannedDate'); }
        if (array_key_exists('estimateMinutes', $plan)) {
            $v = $plan['estimateMinutes'];
            if ($v !== null && (!is_int($v) || $v < 1 || $v > 1440)) { throw $fail('estimateMinutes', 'Between 1 and 1440.'); }
            $out['estimate_minutes'] = $v;
        }
        if (array_key_exists('blockStart', $plan) || array_key_exists('blockEnd', $plan)) {
            $a = $plan['blockStart'] ?? null; $b = $plan['blockEnd'] ?? null;
            if ($a !== null || $b !== null) {
                if (!is_string($a) || !is_string($b) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $a) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $b) || $b <= $a) { throw $fail('blockEnd', 'Give a start and a later end like 16:00.'); }
                $minutes = static fn(string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3);
                [$a, $b] = [$minutes($a), $minutes($b)];
            }
            $out['block_start'] = $a; $out['block_end'] = $b;
        }
        if (array_key_exists('subjectId', $plan)) {
            $v = $plan['subjectId'];
            if ($v !== null && (!is_string($v) || !Ids::isUuid($v) || $this->db->value("SELECT 1 FROM subjects WHERE id = ? AND status = 'active'", [$v]) === null)) { throw $fail('subjectId', 'Unknown subject.'); }
            $out['subject_id'] = $v;
        }
        if (array_key_exists('checklist', $plan)) {
            $list = $plan['checklist'] ?? [];
            if (!is_array($list) || !array_is_list($list) || count($list) > 20) { throw $fail('checklist', 'Up to 20 steps.'); }
            $clean = [];
            foreach ($list as $item) {
                $text = is_array($item) && is_string($item['text'] ?? null) ? trim($item['text']) : '';
                if ($text === '' || mb_strlen($text) > 200) { throw $fail('checklist', 'Each step needs a short text.'); }
                $clean[] = ['text' => $text, 'done' => ($item['done'] ?? false) === true];
            }
            $out['checklist'] = $clean === [] ? null : json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('important', $plan)) {
            if (!is_bool($plan['important'])) { throw $fail('important', 'Must be true or false.'); }
            $out['important'] = $plan['important'] ? 1 : 0;
        }
        if (array_key_exists('repeat', $plan)) {
            $v = $plan['repeat'];
            if ($v !== null && (!is_string($v) || !preg_match('/^(daily|weekly|days:[0-6](,[0-6]){0,6})$/', $v))) { throw $fail('repeat', 'Use daily, weekly or days:0,3.'); }
            $out['repeat_rule'] = $v;
        }
        return $out;
    }

    /** @param array<string, mixed> $columns from columns() */
    public function save(string $uid, string $taskId, array $columns): void
    {
        if ($columns === []) { return; }
        $names = array_keys($columns);
        $this->db->exec('INSERT INTO task_plans (task_id, user_id, ' . implode(', ', $names) . ') VALUES (?, ?' . str_repeat(', ?', count($names)) . ') ON DUPLICATE KEY UPDATE '
            . implode(', ', array_map(static fn(string $n): string => "$n = VALUES($n)", $names)), [$taskId, $uid, ...array_values($columns)]);
    }

    /** Adds `plan` and `actualMinutes` to presented tasks. @param list<array<string, mixed>> $tasks @return list<array<string, mixed>> */
    public function decorate(string $uid, array $tasks): array
    {
        if ($tasks === [] || !$this->available()) { return $tasks; }
        $ids = array_column($tasks, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $plans = [];
        foreach ($this->db->all("SELECT * FROM task_plans WHERE user_id = ? AND task_id IN ($in)", [$uid, ...$ids]) as $p) { $plans[$p['task_id']] = $p; }
        $spent = [];
        foreach ($this->db->all("SELECT task_id, SUM(focus_seconds) AS s FROM focus_sessions WHERE user_id = ? AND task_id IN ($in) GROUP BY task_id", [$uid, ...$ids]) as $r) { $spent[$r['task_id']] = intdiv((int) $r['s'], 60); }
        $clock = static fn(mixed $m): ?string => $m === null ? null : sprintf('%02d:%02d', intdiv((int) $m, 60), (int) $m % 60);
        return array_map(static function (array $t) use ($plans, $spent, $clock): array {
            $p = $plans[$t['id']] ?? [];
            return $t + ['actualMinutes' => $spent[$t['id']] ?? 0, 'plan' => [
                'plannedDate' => $p['planned_date'] ?? null, 'estimateMinutes' => isset($p['estimate_minutes']) ? (int) $p['estimate_minutes'] : null,
                'blockStart' => $clock($p['block_start'] ?? null), 'blockEnd' => $clock($p['block_end'] ?? null), 'subjectId' => $p['subject_id'] ?? null,
                'checklist' => json_decode((string) ($p['checklist'] ?? ''), true) ?: [], 'important' => (bool) ($p['important'] ?? false), 'repeat' => $p['repeat_rule'] ?? null]];
        }, $tasks);
    }

    /** A finished repeating task makes its next occurrence, once. Runs inside the completing transaction. @param array<string, mixed> $task row */
    public function repeat(array $task): void
    {
        if (!$this->available()) { return; }
        $p = $this->db->one('SELECT * FROM task_plans WHERE task_id = ? AND repeat_rule IS NOT NULL AND repeated = 0 FOR UPDATE', [$task['id']]);
        if ($p === null) { return; }
        $from = $p['planned_date'] ?? self::today();
        $next = self::nextDay($p['repeat_rule'], $from);
        $shift = (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($next))->format('%r%a');
        $due = $task['due_at'] === null ? null : Clock::plus("$shift days", $task['due_at']);
        $id = Ids::uuidv7(); $now = Clock::db();
        $this->db->exec('INSERT INTO tasks (id, user_id, title, description, priority, due_at, source_type, source_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$id, $task['user_id'], $task['title'], $task['description'], $task['priority'], $due, $task['source_type'], $task['source_id'], $now, $now]);
        $steps = array_map(static fn(array $s): array => ['text' => $s['text'], 'done' => false], json_decode((string) $p['checklist'], true) ?: []);
        $this->save($task['user_id'], $id, ['subject_id' => $p['subject_id'], 'planned_date' => $next, 'estimate_minutes' => $p['estimate_minutes'], 'block_start' => $p['block_start'], 'block_end' => $p['block_end'],
            'checklist' => $steps === [] ? null : json_encode($steps, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'important' => $p['important'], 'repeat_rule' => $p['repeat_rule']]);
        $this->db->exec('UPDATE task_plans SET repeated = 1 WHERE task_id = ?', [$task['id']]);
    }

    public function dailyMinutes(string $uid): int
    {
        $v = $this->available() ? $this->db->value('SELECT daily_minutes FROM planner_prefs WHERE user_id = ?', [$uid]) : null;
        return $v === null ? self::DEFAULT_MINUTES : (int) $v;
    }

    public function setDailyMinutes(string $uid, int $minutes): void
    {
        $this->requireTables();
        $this->db->exec('INSERT INTO planner_prefs (user_id, daily_minutes, updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE daily_minutes = VALUES(daily_minutes), updated_at = VALUES(updated_at)', [$uid, $minutes, Clock::db()]);
    }

    /** Tasks that belong to the days [from, to] (planned, due or finished there) plus the open ones left behind. @return array<string, mixed> */
    public function range(string $uid, string $from, string $to): array
    {
        $this->requireTables();
        if ($to < $from || self::addDays($from, 45) < $to) { throw HttpException::validation([['field' => 'to', 'message' => 'Choose at most 46 days.']]); }
        $a = self::startOf($from); $b = self::startOf(self::addDays($to, 1));
        $open = "t.status IN ('pending','in_progress')";
        $rows = $this->db->all("SELECT t.* FROM tasks t LEFT JOIN task_plans p ON p.task_id = t.id WHERE t.user_id = ? AND t.status <> 'cancelled' AND (
                p.planned_date BETWEEN ? AND ? OR (p.planned_date IS NULL AND t.due_at >= ? AND t.due_at < ?) OR (t.completed_at >= ? AND t.completed_at < ?)
                OR ($open AND (p.planned_date < ? OR (p.planned_date IS NULL AND (t.due_at IS NULL OR t.due_at < ?)))))
            ORDER BY (p.block_start IS NULL), p.block_start, (t.due_at IS NULL), t.due_at, t.created_at, t.id LIMIT 600", [$uid, $from, $to, $a, $b, $a, $b, $from, $a]);
        $tasks = $this->decorate($uid, array_map(TaskService::present(...), $rows));
        foreach ($tasks as &$t) {
            $day = $t['plan']['plannedDate'] ?? ($rows[array_search($t['id'], array_column($rows, 'id'), true)]['due_at'] ?? null);
            if ($day !== null && strlen($day) > 10) { $day = self::tehranDay($day); }
            $t['day'] = $day !== null && $day >= $from && $day <= $to ? $day : null;
        }
        unset($t);
        return ['from' => $from, 'to' => $to, 'dailyMinutes' => $this->dailyMinutes($uid), 'tasks' => $tasks,
            'focusMinutes' => intdiv((int) $this->db->value('SELECT COALESCE(SUM(focus_seconds), 0) FROM focus_sessions WHERE user_id = ? AND started_at >= ? AND started_at < ?', [$uid, $a, $b]), 60),
            'exams' => array_map(static fn(array $e): array => ['id' => $e['id'], 'title' => $e['title'], 'day' => self::tehranDay($e['exam_at'])],
                $this->db->all('SELECT e.id, e.title, e.exam_at FROM exams e WHERE ' . AcademicService::visible('e') . ' AND e.exam_at >= ? AND e.exam_at < ? ORDER BY e.exam_at', [$uid, $a, $b]))];
    }

    /**
     * A proposal only, nothing is saved. Rules: each exam in the next 14 days gets up to three 30-minute sessions on the days
     * before it; each unfinished assignment due in that time gets one the day before. A day that is already full pushes the
     * session earlier; items that already have an open task are skipped.
     * @return list<array<string, mixed>>
     */
    public function draft(string $uid): array
    {
        $this->requireTables();
        $today = self::today(); $limit = self::startOf(self::addDays($today, 15)); $now = Clock::db(); $cap = $this->dailyMinutes($uid);
        $load = [];
        foreach ($this->db->all("SELECT p.planned_date AS d, SUM(COALESCE(p.estimate_minutes, ?)) AS m FROM task_plans p JOIN tasks t ON t.id = p.task_id WHERE p.user_id = ? AND t.status IN ('pending','in_progress') AND p.planned_date >= ? GROUP BY p.planned_date",
            [self::SESSION_MINUTES, $uid, $today]) as $r) { $load[$r['d']] = (int) $r['m']; }
        $has = [];
        foreach ($this->db->all("SELECT source_type, source_id FROM tasks WHERE user_id = ? AND source_type IN ('exam','assignment') AND status IN ('pending','in_progress')", [$uid]) as $r) { $has[$r['source_type'] . $r['source_id']] = true; }

        $out = [];
        $place = function (string $latest) use (&$load, $cap, $today): ?string {
            for ($d = max($latest, $today); $d >= $today; $d = self::addDays($d, -1)) {
                if (($load[$d] ?? 0) + self::SESSION_MINUTES <= $cap) { $load[$d] = ($load[$d] ?? 0) + self::SESSION_MINUTES; return $d; }
            }
            return null;
        };
        $items = $this->db->all('SELECT e.id, e.title, e.subject_id, e.exam_at AS at, \'exam\' AS kind FROM exams e WHERE ' . AcademicService::visible('e') . ' AND e.exam_at > ? AND e.exam_at < ?', [$uid, $now, $limit]);
        array_push($items, ...$this->db->all("SELECT t.id, t.title, t.subject_id, t.due_at AS at, 'assignment' AS kind FROM assignments t LEFT JOIN assignment_user_states s ON s.assignment_id = t.id AND s.user_id = ?
            WHERE " . AcademicService::visible('t') . " AND COALESCE(s.status, 'not_started') <> 'completed' AND t.due_at > ? AND t.due_at < ?", [$uid, $uid, $now, $limit]));
        usort($items, static fn(array $x, array $y): int => [$x['at'], $x['id']] <=> [$y['at'], $y['id']]);
        foreach ($items as $item) {
            if (isset($has[$item['kind'] . $item['id']])) { continue; }
            $dayOf = self::tehranDay($item['at']);
            $left = (int) (new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($dayOf))->format('%a');
            $sessions = $item['kind'] === 'exam' ? max(1, min(3, $left)) : 1;
            for ($n = $sessions; $n >= 1; $n--) {
                $day = $place(self::addDays($dayOf, -$n));
                if ($day === null) { continue; }
                $out[] = ['sourceType' => $item['kind'], 'sourceId' => $item['id'], 'title' => $item['title'], 'subjectId' => $item['subject_id'], 'plannedDate' => $day, 'estimateMinutes' => self::SESSION_MINUTES,
                    'reason' => $item['kind'] === 'exam' ? 'exam' : 'assignment', 'targetDay' => $dayOf];
            }
        }
        usort($out, static fn(array $x, array $y): int => $x['plannedDate'] <=> $y['plannedDate']);
        return $out;
    }

    /** @return array{overdue: int, today: int} */
    public function reminders(string $uid): array
    {
        $now = Clock::db(); $today = self::today();
        $join = $this->available() ? 'LEFT JOIN task_plans p ON p.task_id = t.id' : '';
        $planned = $this->available() ? 'p.planned_date' : 'NULL';
        $r = $this->db->one("SELECT COALESCE(SUM(t.due_at < ?), 0) AS o, COALESCE(SUM((t.due_at IS NULL OR t.due_at >= ?) AND ($planned = ? OR (t.due_at >= ? AND t.due_at < ?))), 0) AS d
            FROM tasks t $join WHERE t.user_id = ? AND t.status IN ('pending','in_progress')", [$now, $now, $today, self::startOf($today), self::startOf(self::addDays($today, 1)), $uid]);
        return ['overdue' => (int) $r['o'], 'today' => (int) $r['d']];
    }

    /** @return list<array<string, mixed>> */
    public function templates(string $uid): array
    {
        if (!$this->available()) { return []; }
        return array_map(static fn(array $r): array => ['id' => $r['id'], 'name' => $r['name'], 'items' => json_decode($r['items'], true)],
            $this->db->all('SELECT id, name, items FROM planner_templates WHERE user_id = ? ORDER BY created_at, id', [$uid]));
    }

    /** @return array<string, mixed> */
    public function addTemplate(string $uid, string $name, mixed $items): array
    {
        $this->requireTables();
        $bad = static fn(string $m): HttpException => HttpException::validation([['field' => 'items', 'message' => $m]]);
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 50) { throw $bad('Between 1 and 50 tasks.'); }
        $clean = [];
        foreach ($items as $i) {
            $title = is_array($i) && is_string($i['title'] ?? null) ? trim($i['title']) : '';
            $offset = is_array($i) ? ($i['dayOffset'] ?? null) : null;
            $minutes = is_array($i) ? ($i['minutes'] ?? null) : null;
            if ($title === '' || mb_strlen($title) > 200 || !is_int($offset) || $offset < 0 || $offset > 13 || ($minutes !== null && (!is_int($minutes) || $minutes < 1 || $minutes > 1440))) { throw $bad('Each task needs a title and a day from 0 to 13.'); }
            $clean[] = ['title' => $title, 'dayOffset' => $offset, 'minutes' => $minutes];
        }
        if ((int) $this->db->value('SELECT COUNT(*) FROM planner_templates WHERE user_id = ?', [$uid]) >= self::MAX_TEMPLATES) { throw HttpException::conflict('TOO_MANY_TEMPLATES', 'Delete a template first.'); }
        $id = Ids::uuidv7();
        $this->db->exec('INSERT INTO planner_templates (id, user_id, name, items, created_at) VALUES (?,?,?,?,?)', [$id, $uid, $name, json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), Clock::db()]);
        return ['id' => $id, 'name' => $name, 'items' => $clean];
    }

    public function deleteTemplate(string $uid, string $id): void
    {
        $this->requireTables();
        if ($this->db->exec('DELETE FROM planner_templates WHERE id = ? AND user_id = ?', [$id, $uid]) === 0) { throw HttpException::notFound('Template not found.'); }
    }
}
