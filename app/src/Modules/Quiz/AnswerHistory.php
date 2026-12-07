<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;

/**
 * Append-only answer history for research (table answer_saves, migration 010). One row per save that changes the stored answer:
 * set (first answer), change (a different answer) or clear. Re-saving the same answer adds nothing. Short-answer text is never
 * kept here, only the option ids of choice questions.
 *
 * Recording is switched on only once 010 is listed in schema_migrations, so the code can reach the host before the migration runs
 * (until then saving answers works exactly as before and nothing is recorded).
 */
final class AnswerHistory
{
    public const MIGRATION = '010_answer_saves.sql';
    /** The most a single save may claim, whatever the client says: one day. */
    public const MAX_VISIBLE_MS = 86400000;

    private ?bool $enabled = null;

    public function __construct(private readonly Database $db) {}

    public function enabled(): bool
    {
        return $this->enabled ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    /**
     * Records one save. Must run inside the transaction that holds the attempt row lock (it numbers the rows of the attempt).
     * @param array<string, mixed> $attempt the locked quiz_attempts row
     * @param array<string, mixed>|null $before the stored answer before this save (null = none)
     * @param array<string, mixed>|null $after the answer after this save (null = cleared)
     * @param int|null $visibleMs time on screen since the question's previous save, as the client reports it
     */
    public function record(array $attempt, string $questionId, string $questionType, ?array $before, ?array $after, string $source, ?int $visibleMs): void
    {
        if (!$this->enabled()) { return; }
        $action = $after === null ? ($before === null ? null : 'clear') : ($before === null ? 'set' : (self::same($before, $after) ? null : 'change'));
        if ($action === null) { return; }
        $now = Clock::db();
        if ($visibleMs !== null) {
            // The question cannot have been on screen longer than the time since its previous save (or since the attempt started).
            $since = (string) ($this->db->value('SELECT MAX(saved_at) FROM answer_saves WHERE attempt_id = ? AND question_id = ?', [$attempt['id'], $questionId]) ?? $attempt['started_at']);
            $visibleMs = max(0, min($visibleMs, self::MAX_VISIBLE_MS, Clock::ms($now) - Clock::ms($since)));
        }
        $options = $after !== null && $questionType !== 'short_answer' && isset($after['optionIds']) ? json_encode(array_values($after['optionIds']), JSON_THROW_ON_ERROR) : null;
        $seq = 1 + (int) $this->db->value('SELECT COALESCE(MAX(seq), 0) FROM answer_saves WHERE attempt_id = ?', [$attempt['id']]);
        $this->db->exec('INSERT INTO answer_saves (id, attempt_id, question_id, seq, action, option_ids, visible_ms, source, saved_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [Ids::uuidv7(), $attempt['id'], $questionId, $seq, $action, $options, $visibleMs, $source, $now]);
    }

    /** The same answer: the same text, or the same set of options in any order. @param array<string, mixed> $a @param array<string, mixed> $b */
    private static function same(array $a, array $b): bool
    {
        $norm = static function (array $x): array {
            if (isset($x['optionIds']) && is_array($x['optionIds'])) { $ids = array_map('strval', $x['optionIds']); sort($ids); return ['optionIds' => $ids]; }
            if (isset($x['matches']) && is_array($x['matches'])) { $m = $x['matches']; ksort($m); return ['matches' => $m]; }
            if (isset($x['order'])) { return ['order' => $x['order']]; }
            return ['text' => (string) ($x['text'] ?? '')];
        };
        return $norm($a) === $norm($b);
    }
}
