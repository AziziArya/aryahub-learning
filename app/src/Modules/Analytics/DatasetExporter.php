<?php
declare(strict_types=1);

namespace AryaHub\Modules\Analytics;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;

/**
 * Pseudonymous research datasets (Learning Analytics). Documented column by column in docs/analytics/dataset-dictionary.md.
 *
 * Privacy rules, enforced here and pinned by tests:
 * - The only person key is users.analytics_id. Never user id, name, email, IP, device, session, or any free text
 *   (task/note/goal titles, feedback, report reasons, short-answer text, idempotency keys that embed user ids).
 * - Students only (role 'student'), with account_status 'active' or 'suspended'. Admins, 'disabled' and 'pending' accounts are left out.
 * - Event metadata goes through a per-event WHITELIST; entity ids are kept only for shared content (quiz, question, ...), never for a
 *   student's private records (task, note, goal, focus session, feedback).
 * Time windows are half-open [from, to) in UTC, at most MAX_RANGE_DAYS wide. Rows are read in keyset chunks, never all at once.
 */
final class DatasetExporter
{
    public const MAX_RANGE_DAYS = 90;
    public const DEFAULT_RANGE_DAYS = 30;
    public const MAX_ROWS = 100000;
    public const ELIGIBLE_STATUSES = ['active', 'suspended'];
    private const CHUNK = 2000;
    private const ELIGIBLE = "u.role = 'student' AND u.account_status IN ('active', 'suspended')";

    /** Column order and type per dataset. Types: id, string, int, float, bool, time (ISO-8601 UTC), json. */
    public const COLUMNS = [
        'students' => ['analytics_id' => 'id', 'signup_month' => 'string'],
        'quiz_attempts' => [
            'attempt_id' => 'id', 'analytics_id' => 'id', 'quiz_id' => 'id', 'quiz_version_id' => 'id', 'quiz_type' => 'string', 'status' => 'string',
            'started_at' => 'time', 'submitted_at' => 'time', 'duration_seconds' => 'int', 'score' => 'float', 'max_score' => 'float', 'percentage' => 'float',
            'correct_count' => 'int', 'incorrect_count' => 'int', 'unanswered_count' => 'int',
        ],
        'quiz_answers' => [
            'attempt_id' => 'id', 'analytics_id' => 'id', 'question_id' => 'id', 'question_type' => 'string', 'selected_option_ids' => 'string',
            'is_correct' => 'bool', 'points_earned' => 'float', 'answered_at' => 'time', 'seconds_since_attempt_start' => 'int',
        ],
        'events' => [
            'event_id' => 'id', 'analytics_id' => 'id', 'event_name' => 'string', 'occurred_at' => 'time', 'entity_type' => 'string', 'entity_id' => 'id',
            'source' => 'string', 'application_version' => 'string', 'metadata' => 'json',
        ],
        'xp' => ['xp_event_id' => 'id', 'analytics_id' => 'id', 'amount' => 'int', 'source_type' => 'string', 'source_id' => 'id', 'reason' => 'string', 'created_at' => 'time'],
        'workspace_daily' => [
            'analytics_id' => 'id', 'date' => 'string', 'tasks_created' => 'int', 'tasks_completed' => 'int', 'notes_created' => 'int', 'goals_created' => 'int',
            'focus_sessions_completed' => 'int', 'focus_minutes' => 'int',
        ],
    ];

    /** Entity types whose ids are shared content, safe to keep. Everything else (task, note, goal, focus_session, feedback, xp) is blanked. */
    public const CONTENT_ENTITIES = ['quiz', 'question', 'assignment', 'exam', 'resource', 'badge', 'challenge'];

    /** XP sources whose source_id is shared content ('creator' points at the quiz). task/focus ids are private and blanked. */
    public const XP_CONTENT_SOURCES = ['quiz', 'challenge', 'assignment', 'creator'];

    /** Metadata keys kept per event. Anything not listed is dropped (e.g. content_reported.reason is free text). */
    public const EVENT_META = [
        'login_completed' => ['deviceNew'],
        'resource_viewed' => ['type'],
        'quiz_started' => ['attemptId'], 'question_answered' => ['attemptId'], 'quiz_abandoned' => ['attemptId'], 'quiz_reviewed' => ['attemptId'],
        'community_quiz_attempted' => ['attemptId'],
        'quiz_submitted' => ['attemptId', 'percentage', 'timedOut', 'durationSeconds'],
        'community_quiz_published' => ['version'],
        'feedback_submitted' => ['category'],
        'streak_updated' => ['current', 'longest'],
        'xp_awarded' => ['amount', 'reason', 'source'],
        'focus_started' => ['timerType', 'plannedSeconds'],
        'focus_completed' => ['timerType', 'plannedSeconds', 'focusSeconds'],
        'note_created' => ['linked'],
        'task_created' => ['sourceType'], 'task_completed' => ['sourceType'],
    ];

    /** $maxRows exists so tests can exercise the cap with a handful of rows; production always uses MAX_ROWS. */
    public function __construct(private readonly Database $db, private readonly int $maxRows = self::MAX_ROWS) {}

    public function maxRows(): int { return $this->maxRows; }

    /** @return array{0: string, 1: string} [from, to) in database format; defaults to the last 30 whole UTC days. */
    public static function range(?string $from, ?string $to): array
    {
        $parse = static fn(string $iso, string $field): string => Clock::parseIso($iso)
            ?? throw HttpException::validation([['field' => $field, 'message' => 'Use an ISO date-time like 2026-05-01T00:00:00Z.']]);
        $t = $to !== null ? $parse($to, 'to') : Clock::db(Clock::now()->setTime(0, 0)->modify('+1 day'));
        $f = $from !== null ? $parse($from, 'from') : Clock::plus('-' . self::DEFAULT_RANGE_DAYS . ' days', $t);
        if ($f >= $t) { throw HttpException::validation([['field' => 'to', 'message' => 'Must be after from.']]); }
        if (Clock::ts($t) - Clock::ts($f) > self::MAX_RANGE_DAYS * 86400) {
            throw HttpException::validation([['field' => 'from', 'message' => 'The range can be at most ' . self::MAX_RANGE_DAYS . ' days.']]);
        }
        return [$f, $t];
    }

    public function count(string $dataset, string $from, string $to): int
    {
        if ($dataset === 'workspace_daily') {
            return (int) $this->db->value('SELECT COUNT(*) FROM (' . $this->dailySql() . ') d', $this->dailyParams($from, $to));
        }
        $s = $this->spec($dataset, $from, $to);
        return (int) $this->db->value("SELECT COUNT(*) {$s['from']}", $s['params']);
    }

    /**
     * Writes the dataset in the chosen format, at most $limit rows (the number that was counted and audited).
     * @param callable(string): void $write
     */
    public function write(string $dataset, string $from, string $to, string $format, bool $bom, int $limit, callable $write): void
    {
        $columns = self::COLUMNS[$dataset];
        $names = array_keys($columns);
        $first = true;
        if ($format === 'csv') {
            $write(($bom ? "\xEF\xBB\xBF" : '') . self::csvLine($names));
        } else {
            $write('{"dataset":' . self::json($dataset) . ',"from":' . self::json(Clock::iso($from)) . ',"to":' . self::json(Clock::iso($to))
                . ',"rowCount":' . $limit . ',"columns":' . self::json($names) . ',"rows":[');
        }
        $n = 0;
        foreach ($this->rows($dataset, $from, $to) as $raw) {
            if ($n >= $limit) { break; }
            $row = self::typed($columns, $raw);
            if ($format === 'csv') {
                $write(self::csvLine(array_values($row)));
            } else {
                $write(($first ? '' : ',') . self::json((object) $row));
                $first = false;
            }
            $n++;
        }
        if ($format === 'json') { $write(']}'); }
    }

    /** CSV-injection guard: a text cell starting with = + - @ (or tab/CR) gets a leading apostrophe. Plain numbers are left alone. */
    public static function csvCell(mixed $v): string
    {
        if ($v === null) { return ''; }
        if (is_bool($v)) { return $v ? '1' : '0'; }
        if (is_array($v) || $v instanceof \stdClass) { $v = self::json($v); }
        $s = (string) $v;
        if (!is_int($v) && !is_float($v) && !preg_match('/^-?\d+(\.\d+)?$/', $s) && preg_match('/^[=+\-@\t\r]/', $s)) { $s = "'" . $s; }
        return preg_match('/[",\r\n]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
    }

    /** @param list<mixed> $cells */
    private static function csvLine(array $cells): string
    {
        return implode(',', array_map(self::csvCell(...), $cells)) . "\r\n";
    }

    private static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $columns @param array<string, mixed> $raw @return array<string, mixed> in column order */
    private static function typed(array $columns, array $raw): array
    {
        $out = [];
        foreach ($columns as $name => $type) {
            $v = $raw[$name] ?? null;
            $out[$name] = $v === null ? null : match ($type) {
                'int' => (int) $v,
                'float' => (float) $v,
                'bool' => (int) $v === 1,
                'time' => Clock::iso((string) $v),
                'json' => $v,
                default => (string) $v,
            };
        }
        return $out;
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function rows(string $dataset, string $from, string $to): \Generator
    {
        if ($dataset === 'workspace_daily') {
            yield from $this->dailyRows($from, $to);
            return;
        }
        $s = $this->spec($dataset, $from, $to);
        $after = null;
        while (true) {
            $sql = "SELECT {$s['select']}, {$s['t']} AS k_t, {$s['id']} AS k_id {$s['from']}";
            $params = $s['params'];
            if ($after !== null) {
                $sql .= " AND ({$s['t']} > ? OR ({$s['t']} = ? AND {$s['id']} > ?))";
                array_push($params, $after[0], $after[0], $after[1]);
            }
            $chunk = $this->db->all($sql . " ORDER BY {$s['t']}, {$s['id']} LIMIT " . self::CHUNK, $params);
            foreach ($chunk as $r) { yield ($s['map'] ?? null) ? ($s['map'])($r) : $r; }
            if (count($chunk) < self::CHUNK) { return; }
            $last = $chunk[count($chunk) - 1];
            $after = [(string) $last['k_t'], (string) $last['k_id']];
        }
    }

    /** @return array{select: string, from: string, t: string, id: string, params: list<string>, map?: \Closure} */
    private function spec(string $dataset, string $from, string $to): array
    {
        $w = [$from, $to];
        return match ($dataset) {
            // The roster: every eligible student who had signed up before the end of the window. Only the month of sign-up is kept.
            'students' => [
                'select' => "u.analytics_id, DATE_FORMAT(u.created_at, '%Y-%m') AS signup_month",
                'from' => 'FROM users u WHERE ' . self::ELIGIBLE . ' AND u.created_at < ?', 't' => 'u.created_at', 'id' => 'u.id', 'params' => [$to],
            ],
            'quiz_attempts' => [
                'select' => 'a.id AS attempt_id, u.analytics_id, v.quiz_id, a.quiz_version_id, z.quiz_type, a.status, a.started_at, a.submitted_at, a.duration_seconds,
                    a.score, a.max_score, a.percentage, a.correct_count, a.incorrect_count, a.unanswered_count',
                'from' => 'FROM quiz_attempts a JOIN users u ON u.id = a.user_id JOIN quiz_versions v ON v.id = a.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id
                    WHERE ' . self::ELIGIBLE . ' AND a.started_at >= ? AND a.started_at < ?',
                't' => 'a.started_at', 'id' => 'a.id', 'params' => $w,
            ],
            // answer_value is read only to list the chosen option ids; a short answer's text is never exported.
            'quiz_answers' => [
                'select' => 'qa.attempt_id, u.analytics_id, qa.question_id, q.question_type, qa.answer_value, qa.is_correct, qa.points_earned, qa.answered_at,
                    TIMESTAMPDIFF(SECOND, a.started_at, qa.answered_at) AS seconds_since_attempt_start',
                'from' => 'FROM quiz_answers qa JOIN quiz_attempts a ON a.id = qa.attempt_id JOIN users u ON u.id = a.user_id JOIN questions q ON q.id = qa.question_id
                    WHERE ' . self::ELIGIBLE . ' AND qa.answered_at >= ? AND qa.answered_at < ?',
                't' => 'qa.answered_at', 'id' => 'qa.id', 'params' => $w,
                'map' => static function (array $r): array {
                    $ids = null;
                    if ($r['question_type'] !== 'short_answer') {
                        $v = json_decode((string) $r['answer_value'], true);
                        $opts = is_array($v) && isset($v['optionIds']) && is_array($v['optionIds']) ? array_values(array_filter($v['optionIds'], static fn($x): bool => is_string($x) && preg_match('/^[0-9a-f-]{36}$/i', $x) === 1)) : [];
                        $ids = $opts === [] ? null : implode(';', $opts);
                    }
                    unset($r['answer_value']);
                    return ['selected_option_ids' => $ids] + $r;
                },
            ],
            'events' => [
                'select' => 'e.id AS event_id, u.analytics_id, e.event_name, e.occurred_at, e.entity_type, e.entity_id, e.source, e.application_version, e.metadata',
                'from' => 'FROM analytics_events e JOIN users u ON u.id = e.user_id WHERE ' . self::ELIGIBLE . ' AND e.occurred_at >= ? AND e.occurred_at < ?',
                't' => 'e.occurred_at', 'id' => 'e.id', 'params' => $w,
                'map' => static function (array $r): array {
                    if (!in_array((string) $r['entity_type'], self::CONTENT_ENTITIES, true)) { $r['entity_id'] = null; }
                    $r['metadata'] = self::eventMeta((string) $r['event_name'], $r['metadata']);
                    return $r;
                },
            ],
            // idempotency_key is never selected: it embeds internal user ids.
            'xp' => [
                'select' => 'x.id AS xp_event_id, u.analytics_id, x.amount, x.source_type, x.source_id, x.reason, x.created_at',
                'from' => 'FROM xp_events x JOIN users u ON u.id = x.user_id WHERE ' . self::ELIGIBLE . ' AND x.created_at >= ? AND x.created_at < ?',
                't' => 'x.created_at', 'id' => 'x.id', 'params' => $w,
                'map' => static function (array $r): array {
                    if (!in_array((string) $r['source_type'], self::XP_CONTENT_SOURCES, true)) { $r['source_id'] = null; }
                    return $r;
                },
            ],
            default => throw HttpException::notFound('Unknown dataset.'),
        };
    }

    /** Whitelisted, scalar-only metadata as a JSON object string ('{}' when nothing is kept). */
    public static function eventMeta(string $event, mixed $raw): string
    {
        $m = json_decode((string) $raw, true);
        $out = [];
        if (is_array($m)) {
            foreach (self::EVENT_META[$event] ?? [] as $k) {
                $v = $m[$k] ?? null;
                if (is_int($v) || is_float($v) || is_bool($v)) { $out[$k] = $v; }
                elseif (is_string($v)) { $out[$k] = mb_substr($v, 0, 64); }
            }
        }
        return $out === [] ? '{}' : self::json($out);
    }

    /** Per student and UTC day: counts and minutes only, never any text. Activity outside [from, to) is not counted. */
    private function dailySql(): string
    {
        return "SELECT u.analytics_id, x.d AS `date`, SUM(x.tc) AS tasks_created, SUM(x.tk) AS tasks_completed, SUM(x.nc) AS notes_created, SUM(x.gc) AS goals_created,
                SUM(x.fc) AS focus_sessions_completed, FLOOR(SUM(x.fs) / 60) AS focus_minutes
            FROM (
                SELECT user_id, DATE(created_at) AS d, 1 AS tc, 0 AS tk, 0 AS nc, 0 AS gc, 0 AS fc, 0 AS fs FROM tasks WHERE created_at >= ? AND created_at < ?
                UNION ALL SELECT user_id, DATE(completed_at), 0, 1, 0, 0, 0, 0 FROM tasks WHERE completed_at >= ? AND completed_at < ?
                UNION ALL SELECT user_id, DATE(created_at), 0, 0, 1, 0, 0, 0 FROM notes WHERE created_at >= ? AND created_at < ?
                UNION ALL SELECT user_id, DATE(created_at), 0, 0, 0, 1, 0, 0 FROM goals WHERE created_at >= ? AND created_at < ?
                UNION ALL SELECT user_id, DATE(ended_at), 0, 0, 0, 0, 1, focus_seconds FROM focus_sessions
                    WHERE status = 'completed' AND timer_type NOT IN ('short_break', 'long_break') AND ended_at >= ? AND ended_at < ?
            ) x JOIN users u ON u.id = x.user_id WHERE " . self::ELIGIBLE . ' GROUP BY u.analytics_id, x.d';
    }

    /** @return list<string> */
    private function dailyParams(string $from, string $to): array
    {
        return [$from, $to, $from, $to, $from, $to, $from, $to, $from, $to];
    }

    /** One UTC day per query, so memory stays bounded by the number of students. @return \Generator<int, array<string, mixed>> */
    private function dailyRows(string $from, string $to): \Generator
    {
        $day = new \DateTimeImmutable(substr($from, 0, 10) . ' 00:00:00', new \DateTimeZone('UTC'));
        while (Clock::db($day) < $to) {
            $lo = max($from, Clock::db($day));
            $hi = min($to, Clock::db($day->modify('+1 day')));
            foreach ($this->db->all($this->dailySql() . ' ORDER BY u.analytics_id', $this->dailyParams($lo, $hi)) as $r) { yield $r; }
            $day = $day->modify('+1 day');
        }
    }
}
