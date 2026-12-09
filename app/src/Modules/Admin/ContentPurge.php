<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Academic\FileService;
use AryaHub\Modules\Academic\SubjectDirectory;
use AryaHub\Modules\Audit\AuditLog;

/**
 * Permanent deletion of content by the administrator (archiving stays the reversible choice).
 * It is a real delete: what hangs on the item (attempts, answers, events, review cards, files, links) goes with it.
 * What belongs to a student on its own (study time, a task made from the item) stays and only loses the link.
 * XP, badges and streaks already earned are not taken back. A subject is deleted only when nothing is filed under it.
 */
final class ContentPurge
{
    public const ENTITIES = ['quizzes', 'assignments', 'exams', 'resources', 'subjects'];
    private const SINGULAR = ['quizzes' => 'quiz', 'assignments' => 'assignment', 'exams' => 'exam', 'resources' => 'resource', 'subjects' => 'subject'];
    /** table => [column, ...] that link two kinds of content */
    private const LINKS = [
        'quizzes' => ['assignment_quizzes' => 'quiz_id', 'exam_quizzes' => 'quiz_id', 'resource_quizzes' => 'quiz_id'],
        'assignments' => ['assignment_quizzes' => 'assignment_id', 'resource_assignments' => 'assignment_id', 'exam_assignments' => 'assignment_id'],
        'exams' => ['exam_quizzes' => 'exam_id', 'resource_exams' => 'exam_id', 'exam_assignments' => 'exam_id'],
        'resources' => ['resource_quizzes' => 'resource_id', 'resource_assignments' => 'resource_id', 'resource_exams' => 'resource_id'],
        'subjects' => [],
    ];

    /** @var array<string, true>|null */
    private ?array $applied = null;

    public function __construct(private readonly Database $db, private readonly AuditLog $audit, private readonly FileService $files) {}

    private function has(string $migration): bool
    {
        $this->applied ??= array_fill_keys(array_column($this->db->all('SELECT name FROM schema_migrations'), 'name'), true);
        return isset($this->applied[$migration]);
    }

    private function count(string $sql, array $params): int { return (int) $this->db->value($sql, $params); }

    private static function marks(array $values): string { return implode(',', array_fill(0, count($values), '?')); }

    /** @return list<string> */
    private function column(string $sql, array $params): array { return array_column($this->db->all($sql, $params), 'id'); }

    /** @return array{id: string, title: string, counts: array<string, int>, dependents: int, blocked: bool} */
    private function inspect(string $entity, string $id): array
    {
        $titleColumn = $entity === 'subjects' ? 'name' : 'title';
        $row = $this->db->one("SELECT $titleColumn AS t FROM $entity WHERE id = ?", [$id]) ?? throw HttpException::notFound('Not found.');
        $kind = self::SINGULAR[$entity];
        $c = [];
        $blocked = false;
        if ($entity === 'subjects') {
            $topics = '(SELECT id FROM topics WHERE subject_id = ?)';
            foreach (['assignments', 'exams', 'resources', 'quizzes'] as $table) { $c[$table] = $this->count("SELECT COUNT(*) FROM $table WHERE subject_id = ? OR topic_id IN $topics", [$id, $id]); }
            $c['questions'] = $this->count("SELECT COUNT(*) FROM questions WHERE topic_id IN $topics", [$id]);
            $c['notes'] = $this->count('SELECT COUNT(*) FROM notes WHERE subject_id = ?', [$id]);
            if ($this->has('015_planner.sql')) { $c['plans'] = $this->count('SELECT COUNT(*) FROM task_plans WHERE subject_id = ?', [$id]); }
            if ($this->has('018_study_room.sql')) { $c['studySessions'] = $this->count('SELECT COUNT(*) FROM study_sessions WHERE subject_id = ?', [$id]); }
            $blocked = array_sum($c) > 0;
            $c['topics'] = $this->count('SELECT COUNT(*) FROM topics WHERE subject_id = ?', [$id]);
        } else {
            $events = "entity_type = '$kind' AND entity_id = ?";
            $eventParams = [$id];
            if ($entity === 'quizzes') {
                $attempts = 'FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id WHERE v.quiz_id = ?';
                $questions = $this->column('SELECT q.id FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE v.quiz_id = ?', [$id]);
                $c['attempts'] = $this->count("SELECT COUNT(*) $attempts", [$id]);
                $c['results'] = $this->count("SELECT COUNT(*) $attempts AND a.status = 'submitted'", [$id]);
                $c['students'] = $this->count("SELECT COUNT(DISTINCT a.user_id) $attempts", [$id]);
                if ($questions !== []) {
                    $in = self::marks($questions);
                    $events = "($events) OR (entity_type = 'question' AND entity_id IN ($in))";
                    $eventParams = [$id, ...$questions];
                    if ($this->has('014_review.sql')) { $c['reviewItems'] = $this->count("SELECT COUNT(*) FROM review_items WHERE question_id IN ($in)", $questions); }
                }
                $c['ratings'] = $this->count('SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = ?', [$id]);
                $c['reports'] = $this->count('SELECT COUNT(*) FROM quiz_reports WHERE quiz_id = ?', [$id]);
                if ($this->has('016_study_groups.sql')) {
                    $c['groupShares'] = $this->count('SELECT COUNT(*) FROM study_group_quizzes WHERE quiz_id = ?', [$id]);
                    $c['weekly'] = $this->count('SELECT COUNT(*) FROM weekly_challenges WHERE quiz_id = ?', [$id]);
                }
            }
            $c['events'] = $this->count("SELECT COUNT(*) FROM analytics_events WHERE $events", $eventParams);
            if ($entity === 'assignments') { $c['studentStates'] = $this->count('SELECT COUNT(*) FROM assignment_user_states WHERE assignment_id = ?', [$id]); }
            $c['links'] = 0;
            foreach (self::LINKS[$entity] as $table => $column) { $c['links'] += $this->count("SELECT COUNT(*) FROM $table WHERE $column = ?", [$id]); }
            if ($this->has('017_content_files.sql') && ($entity === 'assignments' || $entity === 'resources')) { $c['files'] = $this->count("SELECT COUNT(*) FROM content_files WHERE {$kind}_id = ?", [$id]); }
            if ($this->has('011_content_suggestions.sql')) { $c['suggestions'] = $this->count('SELECT COUNT(*) FROM content_suggestions WHERE target_type = ? AND target_id = ?', [$kind, $id]); }
            $c['noteLinks'] = $this->count('SELECT COUNT(*) FROM note_links WHERE entity_type = ? AND entity_id = ?', [$kind, $id]);
            // these stay and only lose the link
            $c['tasks'] = $this->count('SELECT COUNT(*) FROM tasks WHERE source_type = ? AND source_id = ?', [$kind, $id]);
            if ($entity !== 'exams') { $c['focusSessions'] = $this->count("SELECT COUNT(*) FROM focus_sessions WHERE {$kind}_id = ?", [$id]); }
        }
        $c = array_filter($c);
        return ['id' => $id, 'title' => (string) $row['t'], 'counts' => $c, 'dependents' => array_sum($c), 'blocked' => $blocked];
    }

    /** What to type when something depends on the choice: the title of one item, or "حذف N" for several. */
    private static function phrase(array $items): ?string
    {
        if (array_sum(array_column($items, 'dependents')) === 0) { return null; }
        return count($items) === 1 ? $items[0]['title'] : 'حذف ' . count($items);
    }

    private static function typed(string $text): string
    {
        return SubjectDirectory::key(strtr($text, array_combine(['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'], ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'])));
    }

    /** @param list<string> $ids */
    private function inspectAll(string $entity, array $ids): array { return array_map(fn(string $id): array => $this->inspect($entity, $id), $ids); }

    /** @param list<string> $ids @return array{items: list<array<string, mixed>>, phrase: string|null} */
    public function preview(string $entity, array $ids): array
    {
        $items = $this->inspectAll($entity, $ids);
        return ['items' => $items, 'phrase' => self::phrase($items)];
    }

    /** All or nothing. @param list<string> $ids @return int number of items deleted */
    public function delete(string $actorId, string $entity, array $ids, string $confirm): int
    {
        $diskFiles = [];
        // where the integrity triggers exist they let only this through (migration 021)
        $this->db->exec('SET @aryahub_purge = 1');
        try {
            $this->db->transaction(function () use ($actorId, $entity, $ids, $confirm, &$diskFiles): void {
                $diskFiles = [];
                foreach ($ids as $id) { $this->db->one("SELECT 1 FROM $entity WHERE id = ? FOR UPDATE", [$id]); }
                $items = $this->inspectAll($entity, $ids);
                if (array_filter(array_column($items, 'blocked')) !== []) { throw HttpException::conflict('SUBJECT_IN_USE', 'Something is filed under this subject: merge or archive it instead.'); }
                $phrase = self::phrase($items);
                if ($phrase !== null && self::typed($confirm) !== self::typed($phrase)) { throw HttpException::badRequest('CONFIRMATION_MISMATCH', 'Type the shown text to confirm the deletion.'); }
                foreach ($items as $item) {
                    array_push($diskFiles, ...$this->erase($entity, $item['id']));
                    $this->audit->audit($actorId, "$entity.deleted", self::SINGULAR[$entity], $item['id'], ['title' => $item['title'], 'removed' => $item['counts'], 'bulk' => count($items) > 1]);
                }
            });
        } catch (DatabaseException $e) {
            if (!str_contains($e->getMessage(), 'immutable')) { throw $e; }
            // Ask the database, not a flag: only say "run 021" while the live delete triggers really are the strict ones.
            if ($this->deleteTriggersRelaxed() === true) {
                throw HttpException::conflict('PURGE_BLOCKED', 'A database integrity trigger refused the deletion although migration 021 is in place.');
            }
            throw HttpException::conflict('PURGE_NEEDS_MIGRATION', 'A published quiz can be deleted after the database migration 021.');
        } finally {
            $this->db->exec('SET @aryahub_purge = NULL');
        }
        $this->files->unlinkStored($diskFiles);   // only after the rows are really gone
        return count($ids);
    }

    /** True when all three delete triggers of 007 carry the purge exception of 021, false when one is still strict, null when unknown. */
    private function deleteTriggersRelaxed(): ?bool
    {
        try {
            $rows = $this->db->all("SELECT action_statement AS s FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_versions_frozen_delete', 'trg_questions_frozen_delete', 'trg_options_frozen_delete')");
        } catch (DatabaseException) {
            return null;
        }
        if (count($rows) !== 3) { return null; }
        foreach ($rows as $r) { if (!str_contains((string) $r['s'], 'aryahub_purge')) { return false; } }
        return true;
    }

    /** @return list<string> stored file names to remove from disk */
    private function erase(string $entity, string $id): array
    {
        $db = $this->db;
        if ($entity === 'subjects') {
            $db->exec('DELETE FROM topics WHERE subject_id = ?', [$id]);
            $db->exec('DELETE FROM subjects WHERE id = ?', [$id]);
            return [];
        }
        $kind = self::SINGULAR[$entity];
        $stored = [];
        foreach (self::LINKS[$entity] as $table => $column) { $db->exec("DELETE FROM $table WHERE $column = ?", [$id]); }
        $db->exec("UPDATE tasks SET source_type = 'manual', source_id = NULL WHERE source_type = ? AND source_id = ?", [$kind, $id]);
        $db->exec('DELETE FROM note_links WHERE entity_type = ? AND entity_id = ?', [$kind, $id]);
        if ($this->has('011_content_suggestions.sql')) { $db->exec('DELETE FROM content_suggestions WHERE target_type = ? AND target_id = ?', [$kind, $id]); }
        if ($entity !== 'exams') { $db->exec("UPDATE focus_sessions SET {$kind}_id = NULL WHERE {$kind}_id = ?", [$id]); }
        $db->exec('DELETE FROM analytics_events WHERE entity_type = ? AND entity_id = ?', [$kind, $id]);
        if ($this->has('017_content_files.sql') && ($entity === 'assignments' || $entity === 'resources')) {
            $stored = array_column($db->all("SELECT stored_name FROM content_files WHERE {$kind}_id = ?", [$id]), 'stored_name');
            $db->exec("DELETE FROM content_files WHERE {$kind}_id = ?", [$id]);
        }
        if ($entity === 'assignments') { $db->exec('DELETE FROM assignment_user_states WHERE assignment_id = ?', [$id]); }
        if ($entity === 'quizzes') {
            $versions = '(SELECT id FROM quiz_versions WHERE quiz_id = ?)';
            $questions = "(SELECT id FROM questions WHERE quiz_version_id IN $versions)";
            $attempts = "(SELECT id FROM quiz_attempts WHERE quiz_version_id IN $versions)";
            $db->exec("DELETE FROM analytics_events WHERE entity_type = 'question' AND entity_id IN $questions", [$id]);
            if ($this->has('010_answer_saves.sql')) { $db->exec("DELETE FROM answer_saves WHERE attempt_id IN $attempts", [$id]); }
            $db->exec("DELETE FROM quiz_answers WHERE attempt_id IN $attempts", [$id]);
            $db->exec("DELETE FROM quiz_attempts WHERE quiz_version_id IN $versions", [$id]);
            $db->exec("DELETE FROM question_options WHERE question_id IN $questions", [$id]);
            $db->exec("DELETE FROM questions WHERE quiz_version_id IN $versions", [$id]);   // review cards go by cascade
            foreach (['quiz_ratings', 'quiz_reports'] as $table) { $db->exec("DELETE FROM $table WHERE quiz_id = ?", [$id]); }
            $db->exec('UPDATE quizzes SET current_version_id = NULL WHERE id = ?', [$id]);
            $db->exec('DELETE FROM quiz_versions WHERE quiz_id = ?', [$id]);
        }
        $db->exec("DELETE FROM $entity WHERE id = ?", [$id]);   // group shares and weekly challenges of a quiz go by cascade
        return $stored;
    }

    /** @return list<string> */
    public static function ids(mixed $ids): array
    {
        $bad = HttpException::validation([['field' => 'ids', 'message' => 'Send between 1 and 100 ids.']]);
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > 100) { throw $bad; }
        foreach ($ids as $id) { if (!is_string($id) || !Ids::isUuid($id)) { throw $bad; } }
        return array_values(array_unique($ids));
    }
}
