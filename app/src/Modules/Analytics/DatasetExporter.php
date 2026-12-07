<?php
declare(strict_types=1);

namespace AryaHub\Modules\Analytics;

use AryaHub\Core\Clock;
use AryaHub\Core\Crypto;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Quiz\AnswerHistory;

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
            'attempt_number' => 'int', 'display_order' => 'int',
        ],
        // D3: one row per answer save that changed the answer (table answer_saves, migration 010). Never any text.
        'answer_events' => [
            'attempt_id' => 'id', 'analytics_id' => 'id', 'question_id' => 'id', 'seq' => 'int', 'action' => 'string', 'source' => 'string',
            'selected_option_ids' => 'string', 'visible_ms' => 'int', 'ms_since_previous_save' => 'int', 'seconds_since_attempt_start' => 'int', 'saved_at' => 'time',
        ],
        // D1: the item dictionary. One row per question of a quiz version that eligible students started in the window. No prompt, option or explanation text.
        'items' => [
            'question_id' => 'id', 'quiz_id' => 'id', 'quiz_version_id' => 'id', 'version_number' => 'int', 'quiz_type' => 'string', 'subject_id' => 'id',
            'quiz_topic_id' => 'id', 'quiz_difficulty' => 'string', 'question_topic_id' => 'id', 'question_difficulty' => 'string', 'question_type' => 'string',
            'points' => 'int', 'position' => 'int', 'option_count' => 'int', 'correct_option_ids' => 'string',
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
        // D4: weekly activity on a relative time axis (weeks since the student signed up), under a key that is new in every export.
        'student_weekly' => [
            'student_key' => 'id', 'week_index' => 'int', 'active_days' => 'int', 'quizzes_submitted' => 'int', 'mean_percentage' => 'float',
            'xp_earned' => 'int', 'tasks_completed' => 'int', 'focus_minutes' => 'int',
        ],
    ];

    /** student_weekly: a week_index is published only when at least this many students have a row in it (default; an admin may lower it). */
    public const K_ANONYMITY = 5;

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

    /** answer_events needs migration 010; until it is applied on the host the export says so instead of failing. */
    public function assertAvailable(string $dataset): void
    {
        if ($dataset === 'answer_events' && !(new AnswerHistory($this->db))->enabled()) {
            throw HttpException::conflict('MIGRATION_PENDING', 'This dataset needs database migration ' . AnswerHistory::MIGRATION . '. Run it on /setup first.');
        }
    }

    public function count(string $dataset, string $from, string $to, int $minStudents = self::K_ANONYMITY): int
    {
        if ($dataset === 'workspace_daily') {
            return (int) $this->db->value('SELECT COUNT(*) FROM (' . $this->dailySql() . ') d', $this->dailyParams($from, $to));
        }
        if ($dataset === 'student_weekly') { return count($this->weeklyRows($from, $to, $minStudents)); }
        $s = $this->spec($dataset, $from, $to);
        return (int) $this->db->value("SELECT COUNT(*) {$s['from']}", $s['params']);
    }

    /**
     * Writes the dataset in the chosen format, at most $limit rows (the number that was counted and audited).
     * @param callable(string): void $write
     */
    public function write(string $dataset, string $from, string $to, string $format, bool $bom, int $limit, callable $write, int $minStudents = self::K_ANONYMITY): void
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
        foreach ($this->rows($dataset, $from, $to, $minStudents) as $raw) {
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
    private function rows(string $dataset, string $from, string $to, int $minStudents): \Generator
    {
        if ($dataset === 'workspace_daily') {
            yield from $this->dailyRows($from, $to);
            return;
        }
        if ($dataset === 'student_weekly') {
            yield from $this->weeklyRows($from, $to, $minStudents);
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
        $orders = [];   // display order cache for one export (quiz_answers)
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
            // attempt_number: the how-many-th attempt of this student at this quiz (any version, any status), by start time.
            // display_order: the 1-based place the question had on this student's screen (the per-attempt shuffle is rebuilt).
            'quiz_answers' => [
                'select' => 'qa.attempt_id, u.analytics_id, qa.question_id, COALESCE(JSON_VALUE(q.metadata, \'$.kind\'), q.question_type) AS question_type, qa.answer_value, qa.is_correct, qa.points_earned, qa.answered_at,
                    TIMESTAMPDIFF(SECOND, a.started_at, qa.answered_at) AS seconds_since_attempt_start, a.quiz_version_id AS k_version,
                    (SELECT COUNT(*) FROM quiz_attempts a2 JOIN quiz_versions v2 ON v2.id = a2.quiz_version_id
                        WHERE a2.user_id = a.user_id AND v2.quiz_id = v.quiz_id AND (a2.started_at < a.started_at OR (a2.started_at = a.started_at AND a2.id <= a.id))) AS attempt_number',
                'from' => 'FROM quiz_answers qa JOIN quiz_attempts a ON a.id = qa.attempt_id JOIN quiz_versions v ON v.id = a.quiz_version_id JOIN users u ON u.id = a.user_id
                    JOIN questions q ON q.id = qa.question_id
                    WHERE ' . self::ELIGIBLE . ' AND qa.answered_at >= ? AND qa.answered_at < ?',
                't' => 'qa.answered_at', 'id' => 'qa.id', 'params' => $w,
                'map' => function (array $r) use (&$orders): array {
                    $r['selected_option_ids'] = in_array($r['question_type'], ['short_answer', 'fill_blank'], true) ? null : self::optionList(json_decode((string) $r['answer_value'], true)['optionIds'] ?? null);
                    unset($r['answer_value']);
                    $r['display_order'] = $this->displayOrder((string) $r['attempt_id'], (string) $r['k_version'], $orders)[(string) $r['question_id']] ?? null;
                    return $r;
                },
            ],
            // ms_since_previous_save: since the attempt's previous recorded save (any question), or since the attempt started for the first one.
            'answer_events' => [
                'select' => "s.attempt_id, u.analytics_id, s.question_id, s.seq, s.action, s.source, s.option_ids, s.visible_ms, s.saved_at,
                    TIMESTAMPDIFF(MICROSECOND, COALESCE(p.saved_at, a.started_at), s.saved_at) DIV 1000 AS ms_since_previous_save,
                    TIMESTAMPDIFF(SECOND, a.started_at, s.saved_at) AS seconds_since_attempt_start",
                'from' => 'FROM answer_saves s JOIN quiz_attempts a ON a.id = s.attempt_id JOIN users u ON u.id = a.user_id
                    LEFT JOIN answer_saves p ON p.attempt_id = s.attempt_id AND p.seq = s.seq - 1
                    WHERE ' . self::ELIGIBLE . ' AND s.saved_at >= ? AND s.saved_at < ?',
                't' => 's.saved_at', 'id' => 's.id', 'params' => $w,
                'map' => static function (array $r): array {
                    $r['selected_option_ids'] = $r['option_ids'] === null ? null : self::optionList(json_decode((string) $r['option_ids'], true));
                    unset($r['option_ids']);
                    return $r;
                },
            ],
            // Questions of every quiz version that an eligible student started in the window, so it joins the quiz_attempts export of the same window.
            'items' => [
                'select' => "q.id AS question_id, v.quiz_id, q.quiz_version_id, v.version_number, z.quiz_type, z.subject_id, z.topic_id AS quiz_topic_id, v.settings AS k_settings,
                    q.topic_id AS question_topic_id, q.difficulty AS question_difficulty, COALESCE(JSON_VALUE(q.metadata, '$.kind'), q.question_type) AS question_type, q.points, q.position,
                    (SELECT COUNT(*) FROM question_options o WHERE o.question_id = q.id) AS option_count,
                    (SELECT GROUP_CONCAT(o.id ORDER BY o.position SEPARATOR ';') FROM question_options o WHERE o.question_id = q.id AND o.is_correct = 1) AS correct_option_ids",
                'from' => 'FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id
                    WHERE EXISTS (SELECT 1 FROM quiz_attempts a JOIN users u ON u.id = a.user_id
                        WHERE a.quiz_version_id = q.quiz_version_id AND ' . self::ELIGIBLE . ' AND a.started_at >= ? AND a.started_at < ?)',
                't' => 'v.created_at', 'id' => 'q.id', 'params' => $w,
                'map' => static function (array $r): array {
                    // The difficulty the quiz had in this version (stored with the version), not today's.
                    $d = (json_decode((string) $r['k_settings'], true) ?: [])['meta']['difficulty'] ?? null;
                    $r['quiz_difficulty'] = in_array($d, ['easy', 'medium', 'hard'], true) ? $d : null;
                    if (in_array($r['question_type'], ['short_answer', 'fill_blank'], true)) { $r['option_count'] = null; $r['correct_option_ids'] = null; }   // its "options" are the accepted answers
                    if (in_array($r['question_type'], ['matching', 'ordering'], true)) { $r['correct_option_ids'] = null; }   // the answer is a pairing or a sequence, not a set of options
                    return $r;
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

    /** Option ids as "id;id" (only well-formed ids; null when none). */
    private static function optionList(mixed $ids): ?string
    {
        $ok = is_array($ids) ? array_values(array_filter($ids, static fn($x): bool => is_string($x) && preg_match('/^[0-9a-f-]{36}$/i', $x) === 1)) : [];
        return $ok === [] ? null : implode(';', $ok);
    }

    /**
     * Question id => 1-based place on the attempt's screen. Rebuilds AttemptService::studentQuestions: by position, or, when the
     * version shuffles questions, by Crypto::hmac(attemptId . questionId, 'q') (a fixed key, not a secret, so this is reproducible).
     * @param array<string, mixed> $cache @return array<string, int>
     */
    private function displayOrder(string $attemptId, string $versionId, array &$cache): array
    {
        if (isset($cache['a'][$attemptId])) { return $cache['a'][$attemptId]; }
        $cache['v'][$versionId] ??= [
            'shuffle' => (bool) ((json_decode((string) $this->db->value('SELECT settings FROM quiz_versions WHERE id = ?', [$versionId]), true) ?: [])['settings']['shuffle_questions'] ?? false),
            'ids' => array_column($this->db->all('SELECT id FROM questions WHERE quiz_version_id = ? ORDER BY position', [$versionId]), 'id'),
        ];
        $ids = $cache['v'][$versionId]['ids'];
        if ($cache['v'][$versionId]['shuffle']) { usort($ids, static fn($x, $y) => strcmp(Crypto::hmac($attemptId . $x, 'q'), Crypto::hmac($attemptId . $y, 'q'))); }
        return $cache['a'][$attemptId] = array_map(static fn(int $i): int => $i + 1, array_flip($ids));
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

    /**
     * One row per student and week since sign-up with activity inside [from, to). No calendar date and no analytics_id: student_key is a
     * keyed hash with a random key that is thrown away, so it cannot be joined with the other datasets or with another export.
     * Weeks that fewer than $minStudents students share are left out. At most students x 13 rows, so it is built in memory.
     * @return list<array<string, mixed>>
     */
    private function weeklyRows(string $from, string $to, int $minStudents): array
    {
        $rows = $this->db->all("SELECT u.analytics_id, TIMESTAMPDIFF(DAY, u.created_at, x.happened) DIV 7 AS week_index, COUNT(DISTINCT DATE(x.happened)) AS active_days,
                SUM(x.qs) AS quizzes_submitted, ROUND(AVG(x.pct), 2) AS mean_percentage, SUM(x.xp) AS xp_earned, SUM(x.tk) AS tasks_completed, FLOOR(SUM(x.fs) / 60) AS focus_minutes
            FROM (
                SELECT user_id, submitted_at AS happened, 1 AS qs, percentage AS pct, 0 AS xp, 0 AS tk, 0 AS fs FROM quiz_attempts WHERE submitted_at >= ? AND submitted_at < ?
                UNION ALL SELECT user_id, created_at, 0, NULL, amount, 0, 0 FROM xp_events WHERE created_at >= ? AND created_at < ?
                UNION ALL SELECT user_id, completed_at, 0, NULL, 0, 1, 0 FROM tasks WHERE completed_at >= ? AND completed_at < ?
                UNION ALL SELECT user_id, ended_at, 0, NULL, 0, 0, focus_seconds FROM focus_sessions
                    WHERE status = 'completed' AND timer_type NOT IN ('short_break', 'long_break') AND ended_at >= ? AND ended_at < ?
            ) x JOIN users u ON u.id = x.user_id WHERE " . self::ELIGIBLE . ' AND x.happened >= u.created_at GROUP BY u.analytics_id, week_index',
            [$from, $to, $from, $to, $from, $to, $from, $to]);
        $perWeek = array_count_values(array_map(static fn(array $x): int => (int) $x['week_index'], $rows));
        $secret = random_bytes(32);
        $out = [];
        foreach ($rows as $x) {
            if ($perWeek[(int) $x['week_index']] < $minStudents) { continue; }
            $x['student_key'] = substr(hash_hmac('sha256', (string) $x['analytics_id'], $secret), 0, 20);
            unset($x['analytics_id']);
            $out[] = $x;
        }
        usort($out, static fn(array $a, array $b): int => [$a['student_key'], (int) $a['week_index']] <=> [$b['student_key'], (int) $b['week_index']]);
        return $out;
    }
}
