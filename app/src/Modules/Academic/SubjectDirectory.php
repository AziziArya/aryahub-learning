<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Audit\AuditLog;

/**
 * Subjects and topics by NAME: the administrator may type any name and it is found or created.
 * Two spellings are the same name when they differ only in spaces, zero-width non-joiners, Arabic/Persian yeh and kaf, or case.
 * A topic cannot exist without a subject, so a topic typed with no subject goes under GENERAL.
 * The callers run inside their own transaction.
 */
final class SubjectDirectory
{
    public const GENERAL = 'عمومی';
    public const MAX_NAME = 150;

    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    /** What gets stored: trimmed, single spaces, Persian yeh and kaf. */
    public static function clean(string $name): string
    {
        $name = strtr($name, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک']);
        // Not trim(): it works on bytes and would cut the last byte off letters such as the Persian yeh.
        return (string) preg_replace(['/\s+/u', '/^[\s\x{200C}]+|[\s\x{200C}]+$/u'], [' ', ''], $name);
    }

    /** What gets compared (mirrored in public/assets/js/core/names.js). */
    public static function key(string $name): string
    {
        return (string) preg_replace('/[\s\x{200C}\x{200D}\x{200E}\x{200F}\x{0640}]+/u', '', mb_strtolower(strtr($name, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک'])));
    }

    /** @return array<string, mixed>|null an active row wins over an archived one */
    private static function match(array $rows, string $key): ?array
    {
        $found = null;
        foreach ($rows as $r) {
            if (self::key($r['name']) !== $key) { continue; }
            if ($r['status'] === 'active') { return $r; }
            $found ??= $r;
        }
        return $found;
    }

    private static function checked(string $name): string
    {
        $name = self::clean($name);
        if (mb_strlen($name) > self::MAX_NAME) { throw HttpException::validation([['field' => 'name', 'message' => 'Use at most ' . self::MAX_NAME . ' characters.']]); }
        return $name;
    }

    /** An existing archived item that is named again becomes active again. */
    public function revive(string $table, string $actorId, string $id): void
    {
        $entity = $table === 'topics' ? 'topic' : 'subject';
        if ($this->db->exec("UPDATE $table SET status = 'active', updated_at = ? WHERE id = ? AND status = 'archived'", [Clock::db(), $id]) > 0) {
            $this->audit->audit($actorId, "$table.updated", $entity, $id, ['via' => 'name', 'status' => ['from' => 'archived', 'to' => 'active']]);
        }
    }

    /** @return string|null the subject's id, or null for an empty name */
    public function subject(string $actorId, string $name): ?string
    {
        $name = self::checked($name);
        if ($name === '') { return null; }
        $row = self::match($this->db->all('SELECT id, name, status FROM subjects'), self::key($name));
        if ($row !== null) { $this->revive('subjects', $actorId, $row['id']); return $row['id']; }
        $id = Ids::uuidv7();
        $this->db->exec("INSERT INTO subjects (id, name, status, created_at, updated_at) VALUES (?,?,'active',?,?)", [$id, $name, Clock::db(), Clock::db()]);
        $this->audit->audit($actorId, 'subjects.created', 'subject', $id, ['via' => 'name']);
        return $id;
    }

    /** @return array{subjectId: string|null, topicId: string|null} the subject may be GENERAL, created for the topic */
    public function topic(string $actorId, ?string $subjectId, string $name): array
    {
        $name = self::checked($name);
        if ($name === '') { return ['subjectId' => $subjectId, 'topicId' => null]; }
        $subjectId ??= $this->subject($actorId, self::GENERAL);
        $row = self::match($this->db->all('SELECT id, name, status FROM topics WHERE subject_id = ?', [$subjectId]), self::key($name));
        if ($row !== null) { $this->revive('topics', $actorId, $row['id']); return ['subjectId' => $subjectId, 'topicId' => $row['id']]; }
        $id = Ids::uuidv7();
        $this->db->exec("INSERT INTO topics (id, subject_id, name, status, created_at, updated_at) VALUES (?,?,?,'active',?,?)", [$id, $subjectId, $name, Clock::db(), Clock::db()]);
        $this->audit->audit($actorId, 'topics.created', 'topic', $id, ['via' => 'name']);
        return ['subjectId' => $subjectId, 'topicId' => $id];
    }

    /**
     * Everything filed under $fromId moves to $intoId and $fromId is archived (nothing is deleted).
     * A topic the target already has (same name) is not duplicated: content is pointed at the target's topic, while questions of
     * published quizzes, which are frozen, keep the old one.
     */
    public function merge(string $actorId, string $fromId, string $intoId): void
    {
        if ($fromId === $intoId) { throw HttpException::validation([['field' => 'intoId', 'message' => 'Choose a different subject.']]); }
        $this->db->transaction(function () use ($actorId, $fromId, $intoId): void {
            foreach ([$fromId, $intoId] as $id) { $this->db->one('SELECT 1 FROM subjects WHERE id = ?', [$id]) ?? throw HttpException::notFound('Subject not found.'); }
            $targets = $this->db->all('SELECT id, name, status FROM topics WHERE subject_id = ?', [$intoId]);
            foreach ($this->db->all('SELECT id, name FROM topics WHERE subject_id = ?', [$fromId]) as $t) {
                $same = self::match($targets, self::key($t['name']));
                if ($same === null) {
                    $this->db->exec('UPDATE topics SET subject_id = ? WHERE id = ?', [$intoId, $t['id']]);
                    continue;
                }
                foreach (['assignments', 'exams', 'resources', 'quizzes'] as $table) { $this->db->exec("UPDATE $table SET topic_id = ? WHERE topic_id = ?", [$same['id'], $t['id']]); }
                $this->db->exec("UPDATE topics SET status = 'archived' WHERE id = ?", [$t['id']]);
            }
            $tables = ['assignments', 'exams', 'resources', 'quizzes', 'notes'];
            if ($this->db->value("SELECT 1 FROM schema_migrations WHERE name = '015_planner.sql'") !== null) { $tables[] = 'task_plans'; }
            if ($this->db->value("SELECT 1 FROM schema_migrations WHERE name = '018_study_room.sql'") !== null) { $tables[] = 'study_sessions'; }
            foreach ($tables as $table) { $this->db->exec("UPDATE $table SET subject_id = ? WHERE subject_id = ?", [$intoId, $fromId]); }
            $this->db->exec("UPDATE subjects SET status = 'archived', updated_at = ? WHERE id = ?", [Clock::db(), $fromId]);
            $this->revive('subjects', $actorId, $intoId);
            $this->audit->audit($actorId, 'subjects.merged', 'subject', $fromId, ['into' => $intoId]);
        });
    }
}
