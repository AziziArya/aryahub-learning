<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;
use AryaHub\Modules\Audit\AuditLog;

/**
 * Admin CRUD for the five academic entities, driven by one declarative spec so every entity gets identical validation,
 * auditing and unknown-field rejection. All routes are auth=admin (enforced by the Kernel).
 *
 * Field spec: [column, validator rule, kind, requiredOnCreate]. kinds: text | uuid:<table> | datetime | int | enum
 */
final class ContentAdminController
{
    private const STATUS3 = ['draft', 'published', 'archived'];
    private const VIS = ['group', 'platform'];

    /** @return array<string, array{table: string, owner: bool, archivedAt: bool, fields: array<string, array{0: string, 1: array<string, mixed>, 2: string, 3?: bool}>}> */
    private static function specs(): array
    {
        $title = ['type' => 'string', 'trim' => true, 'min' => 1, 'max' => 200];
        $ref = static fn(string $t): array => ['type' => 'string', 'uuid' => true];
        return [
            'subjects' => ['table' => 'subjects', 'owner' => false, 'archivedAt' => false, 'fields' => [
                'name' => ['name', ['type' => 'string', 'trim' => true, 'min' => 1, 'max' => 150], 'text', true], 'description' => ['description', ['type' => 'string', 'max' => 2000], 'text'],
                'status' => ['status', ['type' => 'string', 'enum' => ['active', 'archived']], 'enum']]],
            'topics' => ['table' => 'topics', 'owner' => false, 'archivedAt' => false, 'fields' => [
                'subjectId' => ['subject_id', $ref('s'), 'uuid:subjects', true], 'name' => ['name', ['type' => 'string', 'trim' => true, 'min' => 1, 'max' => 150], 'text', true],
                'description' => ['description', ['type' => 'string', 'max' => 2000], 'text'], 'status' => ['status', ['type' => 'string', 'enum' => ['active', 'archived']], 'enum']]],
            'assignments' => ['table' => 'assignments', 'owner' => true, 'archivedAt' => true, 'fields' => [
                'title' => ['title', $title, 'text', true], 'description' => ['description', ['type' => 'string', 'max' => 10000], 'text'],
                'subjectId' => ['subject_id', $ref('s'), 'uuid:subjects'], 'topicId' => ['topic_id', $ref('t'), 'uuid:topics'], 'groupId' => ['group_id', $ref('g'), 'uuid:user_groups'],
                'assignedAt' => ['assigned_at', ['type' => 'string', 'max' => 40], 'datetime'], 'dueAt' => ['due_at', ['type' => 'string', 'max' => 40], 'datetime'],
                'status' => ['status', ['type' => 'string', 'enum' => self::STATUS3], 'enum'], 'visibility' => ['visibility', ['type' => 'string', 'enum' => self::VIS], 'enum']]],
            'exams' => ['table' => 'exams', 'owner' => true, 'archivedAt' => false, 'fields' => [
                'title' => ['title', $title, 'text', true], 'description' => ['description', ['type' => 'string', 'max' => 10000], 'text'],
                'subjectId' => ['subject_id', $ref('s'), 'uuid:subjects'], 'topicId' => ['topic_id', $ref('t'), 'uuid:topics'], 'groupId' => ['group_id', $ref('g'), 'uuid:user_groups'],
                'examAt' => ['exam_at', ['type' => 'string', 'max' => 40], 'datetime', true], 'durationMinutes' => ['duration_minutes', ['type' => 'int', 'min' => 1, 'max' => 1440], 'int'],
                'status' => ['status', ['type' => 'string', 'enum' => self::STATUS3], 'enum'], 'visibility' => ['visibility', ['type' => 'string', 'enum' => self::VIS], 'enum']]],
            'resources' => ['table' => 'resources', 'owner' => true, 'archivedAt' => true, 'fields' => [
                'title' => ['title', $title, 'text', true], 'description' => ['description', ['type' => 'string', 'max' => 20000], 'text'],
                'resourceType' => ['resource_type', ['type' => 'string', 'enum' => ['pdf', 'presentation', 'document', 'image', 'link', 'text', 'other']], 'enum', true],
                'subjectId' => ['subject_id', $ref('s'), 'uuid:subjects'], 'topicId' => ['topic_id', $ref('t'), 'uuid:topics'], 'groupId' => ['group_id', $ref('g'), 'uuid:user_groups'],
                'externalUrl' => ['external_url', ['type' => 'string', 'max' => 2048], 'url'],
                'status' => ['status', ['type' => 'string', 'enum' => self::STATUS3], 'enum'], 'visibility' => ['visibility', ['type' => 'string', 'enum' => self::VIS], 'enum']]],
        ];
    }

    public function __construct(private readonly Database $db, private readonly AuditLog $audit, private readonly string $entity) {}

    /** Optional additive fields: a subject or topic given by name instead of id; it is found or created when saving. @return array<string, array<string, mixed>> */
    private function nameRules(): array
    {
        $name = ['type' => 'string', 'max' => SubjectDirectory::MAX_NAME, 'nullable' => true];
        return match ($this->entity) { 'subjects' => [], 'topics' => ['subjectName' => $name], default => ['subjectName' => $name, 'topicName' => $name] };
    }

    /** @param array<string, mixed> $in @param array<string, mixed> $cols @param array<string, mixed>|null $before @return array<string, mixed> */
    private function resolveNames(array $in, array $cols, ?array $before, string $actorId): array
    {
        $directory = new SubjectDirectory($this->db, $this->audit);
        if (array_key_exists('subjectName', $in)) {
            $id = $directory->subject($actorId, (string) $in['subjectName']);
            if ($id !== null || !array_key_exists('subject_id', $cols)) { $cols['subject_id'] = $id; }
        }
        if (trim((string) ($in['topicName'] ?? '')) !== '') {
            $subject = array_key_exists('subject_id', $cols) ? $cols['subject_id'] : ($before['subject_id'] ?? null);
            $topic = $directory->topic($actorId, $subject, $in['topicName']);
            $cols['topic_id'] = $topic['topicId'];
            $cols['subject_id'] = $topic['subjectId'];
        } elseif (array_key_exists('topicName', $in) && !array_key_exists('topic_id', $cols)) {
            $cols['topic_id'] = null;
        }
        return $cols;
    }

    /** A unique-name collision is the caller's mistake (409), not a server fault (500). */
    private function conflictOrRethrow(DatabaseException $e): \Throwable
    {
        return $e->isDuplicateKey() ? HttpException::conflict('ALREADY_EXISTS', 'An item with this name already exists.') : $e;
    }

    private function spec(): array { return self::specs()[$this->entity]; }
    private function me(Request $r): Principal { return $r->principal ?? throw HttpException::unauthorized(); }

    private static function id(array $p): string
    {
        Validator::validate(['id' => $p['id'] ?? ''], ['id' => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        return $p['id'];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> column => value */
    private function toColumns(array $in): array
    {
        $out = [];
        foreach ($this->spec()['fields'] as $key => [$col, , $kind]) {
            if (!array_key_exists($key, $in)) { continue; }
            $v = $in[$key];
            if ($v !== null && $kind === 'datetime') { $v = Clock::parseIso($v) ?? throw HttpException::validation([['field' => $key, 'message' => 'Use an ISO date-time like 2026-11-20T09:00:00Z.']]); }
            if ($v !== null && $kind === 'url') {
                $scheme = strtolower((string) parse_url($v, PHP_URL_SCHEME));
                if (!filter_var($v, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) { throw HttpException::validation([['field' => $key, 'message' => 'Only http(s) links are allowed.']]); }   // blocks javascript:/data: URLs
            }
            if ($v !== null && str_starts_with($kind, 'uuid:')) {
                $table = substr($kind, 5);
                if ($this->db->one("SELECT 1 FROM $table WHERE id = ?", [$v]) === null) { throw HttpException::validation([['field' => $key, 'message' => 'Unknown reference.']]); }
            }
            $out[$col] = $v;
        }
        return $out;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function present(array $row): array
    {
        $o = ['id' => $row['id']];
        foreach ($this->spec()['fields'] as $key => [$col, , $kind]) {
            $v = $row[$col] ?? null;
            $o[$key] = $kind === 'datetime' ? Clock::iso($v) : ($kind === 'int' && $v !== null ? (int) $v : $v);
        }
        return $o + ['createdAt' => Clock::iso($row['created_at']), 'updatedAt' => Clock::iso($row['updated_at'])];
    }

    private function rules(bool $create): array
    {
        $rules = [];
        foreach ($this->spec()['fields'] as $key => $f) {
            $isRequired = $f[3] ?? false;
            // Optional non-enum columns are nullable: an explicit null clears them, an absent key leaves them unchanged.
            $rules[$key] = $f[1] + ($create && $isRequired ? ['required' => true] : []) + (!$isRequired && $f[2] !== 'enum' ? ['nullable' => true] : []);
        }
        return $rules;
    }

    public function list(Request $r): Response
    {
        $q = Validator::query($r->query, ['status' => ['type' => 'string', 'max' => 20], 'q' => ['type' => 'string', 'max' => 100]]);
        $nameCol = isset($this->spec()['fields']['title']) ? 'title' : 'name';
        $like = ($q['q'] ?? '') === '' ? null : '%' . preg_replace('/[|%_]/', '|$0', $q['q']) . '%';
        $rows = $this->db->all("SELECT * FROM {$this->spec()['table']} WHERE (? IS NULL OR status = ?) AND (? IS NULL OR $nameCol LIKE ? ESCAPE '|') ORDER BY created_at DESC LIMIT 300", [$q['status'] ?? null, $q['status'] ?? null, $like, $like]);
        return Response::json([$this->entity => array_map($this->present(...), $rows)]);
    }

    public function create(Request $r): Response
    {
        $actor = $this->me($r);
        $rules = $this->rules(true) + $this->nameRules() + ($this->entity === 'resources' ? ['hasFile' => ['type' => 'bool']] : []);
        $body = $r->json();
        // a new topic may name its subject instead of giving its id
        if ($this->entity === 'topics' && is_array($body) && trim((string) (is_string($body['subjectName'] ?? null) ? $body['subjectName'] : '')) !== '') { unset($rules['subjectId']['required']); }
        $in = Validator::validate($body, $rules);
        $cols = $this->toColumns($in);
        if (($in['hasFile'] ?? false) === true) { $cols['storage_reference'] = 'content_files'; }
        if ($this->entity === 'resources' && ($cols['resource_type'] ?? '') !== 'text' && empty($cols['external_url']) && empty($cols['storage_reference'])) {
            throw HttpException::validation([['field' => 'externalUrl', 'message' => 'Give an http(s) link or attach a file, or use type "text".']]);
        }
        $id = Ids::uuidv7(); $now = Clock::db();
        $cols += ['id' => $id, 'created_at' => $now, 'updated_at' => $now];
        if ($this->spec()['owner']) { $cols['created_by'] = $actor->userId; }
        try {
            $this->db->transaction(function () use ($in, $cols, $actor, $id): void {
                $cols = $this->resolveNames($in, $cols, null, $actor->userId);
                $names = array_keys($cols);
                $this->db->exec('INSERT INTO ' . $this->spec()['table'] . ' (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')', array_values($cols));
                $this->audit->audit($actor->userId, $this->entity . '.created', rtrim($this->entity, 's'), $id);
            });
        } catch (DatabaseException $e) {
            throw $this->conflictOrRethrow($e);
        }
        return Response::json([rtrim($this->entity, 's') => $this->present($this->db->one("SELECT * FROM {$this->spec()['table']} WHERE id = ?", [$id]))], 201);
    }

    public function update(Request $r, array $p): Response
    {
        $actor = $this->me($r);
        $id = self::id($p);
        $in = Validator::validate($r->json(), $this->rules(false) + $this->nameRules());
        if ($in === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        $before = $this->db->one("SELECT * FROM {$this->spec()['table']} WHERE id = ?", [$id]) ?? throw HttpException::notFound('Not found.');
        $cols = $this->toColumns($in) + ['updated_at' => Clock::db()];
        if ($this->entity === 'resources') {   // the DB CHECK would answer 500: validate the MERGED row instead
            $type = $cols['resource_type'] ?? $before['resource_type'];
            $url = array_key_exists('external_url', $cols) ? $cols['external_url'] : $before['external_url'];
            if ($type !== 'text' && ($url === null || $url === '') && $before['storage_reference'] === null) {
                throw HttpException::validation([['field' => 'externalUrl', 'message' => 'A link is required unless the resource type is "text".']]);
            }
        }
        $status = $cols['status'] ?? null;
        if ($status === 'published' && in_array($this->entity, ['assignments'], true) && $before['assigned_at'] === null && !array_key_exists('assigned_at', $cols)) { $cols['assigned_at'] = Clock::db(); }
        if ($this->spec()['archivedAt'] && $status !== null) { $cols['archived_at'] = $status === 'archived' ? Clock::db() : null; }
        try {
            $this->db->transaction(function () use ($in, $cols, $id, $actor, $before): void {
                $cols = $this->resolveNames($in, $cols, $before, $actor->userId);
                $set = implode(', ', array_map(static fn(string $c): string => "$c = ?", array_keys($cols)));
                $this->db->exec("UPDATE {$this->spec()['table']} SET $set WHERE id = ?", [...array_values($cols), $id]);
                $changed = array_values(array_diff(array_keys($cols), ['updated_at', 'archived_at']));
                $this->audit->audit($actor->userId, $this->entity . '.updated', rtrim($this->entity, 's'), $id, ['fields' => $changed] + (isset($cols['status']) ? ['status' => ['from' => $before['status'], 'to' => $cols['status']]] : []));
            });
        } catch (DatabaseException $e) {
            throw $this->conflictOrRethrow($e);
        }
        return Response::json([rtrim($this->entity, 's') => $this->present($this->db->one("SELECT * FROM {$this->spec()['table']} WHERE id = ?", [$id]))]);
    }

    /** Replace the set of items linked to an assignment or exam. @param array<string, string> $p */
    public function links(Request $r, array $p): Response
    {
        $actor = $this->me($r);
        $id = self::id($p);
        $map = $this->entity === 'assignments'
            ? ['resourceIds' => ['resource_assignments', 'assignment_id', 'resource_id', 'resources'], 'quizIds' => ['assignment_quizzes', 'assignment_id', 'quiz_id', 'quizzes']]
            : ['resourceIds' => ['resource_exams', 'exam_id', 'resource_id', 'resources'], 'quizIds' => ['exam_quizzes', 'exam_id', 'quiz_id', 'quizzes'], 'assignmentIds' => ['exam_assignments', 'exam_id', 'assignment_id', 'assignments']];
        $rules = [];
        foreach ($map as $k => $_) { $rules[$k] = ['type' => 'any']; }
        $in = Validator::validate($r->json(), $rules);
        if ($in === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        $this->db->one("SELECT 1 FROM {$this->spec()['table']} WHERE id = ?", [$id]) ?? throw HttpException::notFound('Not found.');
        $this->db->transaction(function () use ($in, $map, $id, $actor): void {
            foreach ($in as $k => $ids) {
                if (!is_array($ids) || !array_is_list($ids) || count($ids) > 200) { throw HttpException::validation([['field' => $k, 'message' => 'Send a list of ids.']]); }
                [$link, $own, $other, $table] = $map[$k];
                $ids = array_values(array_unique($ids));
                foreach ($ids as $x) {
                    if (!is_string($x) || !Ids::isUuid($x) || $this->db->one("SELECT 1 FROM $table WHERE id = ?", [$x]) === null) { throw HttpException::validation([['field' => $k, 'message' => 'Unknown id in list.']]); }
                }
                $this->db->exec("DELETE FROM $link WHERE $own = ?", [$id]);
                foreach ($ids as $x) { $this->db->exec("INSERT INTO $link ($own, $other) VALUES (?, ?)", [$id, $x]); }
            }
            $this->audit->audit($actor->userId, $this->entity . '.links_changed', rtrim($this->entity, 's'), $id, ['sets' => array_keys($in)]);
        });
        return Response::json(['linked' => true]);
    }
}
