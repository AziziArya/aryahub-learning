<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Analytics\EventRecorder;

/** Private notes. Content is stored as plain text and must be rendered escaped. Admins have no endpoint to read notes. */
final class NoteService
{
    public const LINK_TYPES = ['resource', 'assignment', 'exam', 'quiz', 'task'];
    public const MAX_NOTES = 1000;

    public function __construct(private readonly Database $db, private readonly EventRecorder $events, private readonly SourceGuard $src) {}

    /** @return list<array{type: string, id: string}> */
    private function links(string $noteId): array
    {
        return array_map(static fn(array $l): array => ['type' => $l['entity_type'], 'id' => $l['entity_id']], $this->db->all('SELECT entity_type, entity_id FROM note_links WHERE note_id = ? ORDER BY entity_type, entity_id', [$noteId]));
    }

    /** @param array<string, mixed> $n @return array<string, mixed> */
    private function present(array $n, bool $full): array
    {
        $o = ['id' => $n['id'], 'title' => $n['title'], 'subjectId' => $n['subject_id'], 'archived' => $n['archived_at'] !== null, 'createdAt' => Clock::iso($n['created_at']), 'updatedAt' => Clock::iso($n['updated_at'])];
        return $full ? $o + ['content' => $n['content'], 'links' => $this->links($n['id'])] : $o + ['excerpt' => mb_substr((string) $n['content'], 0, 160)];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function list(string $uid, ?string $q, string $archived, ?string $subjectId, ?string $linkType, ?string $linkId, int $page, int $size): array
    {
        if (($linkType === null) !== ($linkId === null)) { throw HttpException::validation([['field' => 'linkType', 'message' => 'Send linkType and linkId together.']]); }
        $like = $q === null || $q === '' ? null : '%' . preg_replace('/[|%_]/', '|$0', $q) . '%';
        $w = ['n.user_id = ?', $archived === 'true' ? 'n.archived_at IS NOT NULL' : 'n.archived_at IS NULL']; $p = [$uid];
        if ($like !== null) { $w[] = "(n.title LIKE ? ESCAPE '|' OR n.content LIKE ? ESCAPE '|')"; array_push($p, $like, $like); }
        if ($subjectId !== null) { $w[] = 'n.subject_id = ?'; $p[] = $subjectId; }
        if ($linkType !== null) { $w[] = 'EXISTS (SELECT 1 FROM note_links l WHERE l.note_id = n.id AND l.entity_type = ? AND l.entity_id = ?)'; array_push($p, $linkType, $linkId); }
        $where = implode(' AND ', $w);
        $rows = $this->db->all("SELECT n.* FROM notes n WHERE $where ORDER BY n.updated_at DESC, n.id LIMIT ? OFFSET ?", [...$p, $size, ($page - 1) * $size]);
        return ['items' => array_map(fn(array $n): array => $this->present($n, false), $rows), 'total' => (int) $this->db->value("SELECT COUNT(*) FROM notes n WHERE $where", $p)];
    }

    /** @return array<string, mixed> */
    public function get(string $uid, string $id): array
    {
        return $this->present($this->db->one('SELECT * FROM notes WHERE id = ? AND user_id = ?', [$id, $uid]) ?? throw HttpException::notFound('Note not found.'), true);
    }

    /** @param mixed $links @return list<array{0: string, 1: string}> */
    private function checkLinks(string $uid, mixed $links): array
    {
        if (!is_array($links) || !array_is_list($links) || count($links) > 20) { throw HttpException::validation([['field' => 'links', 'message' => 'Send a list of at most 20 {type, id} objects.']]); }
        $out = [];
        foreach ($links as $i => $l) {
            if (!is_array($l) || array_keys($l) !== ['type', 'id'] || !is_string($l['type']) || !is_string($l['id']) || !in_array($l['type'], self::LINK_TYPES, true)) {
                throw HttpException::validation([['field' => "links[$i]", 'message' => 'Use {"type": resource|assignment|exam|quiz|task, "id": "..."}.']]);
            }
            $this->src->resolve($uid, $l['type'], $l['id'], "links[$i].id");
            $out[$l['type'] . '|' . $l['id']] = [$l['type'], $l['id']];
        }
        return array_values($out);
    }

    private function checkSubject(?string $subjectId): void
    {
        if ($subjectId !== null && $this->db->one('SELECT 1 FROM subjects WHERE id = ?', [$subjectId]) === null) { throw HttpException::validation([['field' => 'subjectId', 'message' => 'Unknown subject.']]); }
    }

    /** @param array<string, mixed> $in validated @return array<string, mixed> */
    public function create(string $uid, array $in): array
    {
        if ((int) $this->db->value('SELECT COUNT(*) FROM notes WHERE user_id = ?', [$uid]) >= self::MAX_NOTES) { throw HttpException::conflict('TOO_MANY_NOTES', 'Note limit reached.'); }
        $links = $this->checkLinks($uid, $in['links'] ?? []); $this->checkSubject($in['subjectId'] ?? null);
        $id = Ids::uuidv7(); $now = Clock::db();
        $this->db->transaction(function () use ($id, $uid, $in, $links, $now): void {
            $this->db->exec('INSERT INTO notes (id, user_id, title, content, subject_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?)', [$id, $uid, $in['title'], $in['content'] ?? '', $in['subjectId'] ?? null, $now, $now]);
            foreach ($links as [$t, $e]) { $this->db->exec('INSERT INTO note_links (note_id, entity_type, entity_id) VALUES (?,?,?)', [$id, $t, $e]); }
            $this->events->record($uid, 'note_created', null, 'note', $id, ['linked' => count($links)]);
        });
        return $this->get($uid, $id);
    }

    /** @param array<string, mixed> $in validated partial @return array<string, mixed> */
    public function update(string $uid, string $id, array $in): array
    {
        $seen = $in['ifUpdatedAt'] ?? null; unset($in['ifUpdatedAt']);
        if ($in === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        $this->get($uid, $id);
        $links = array_key_exists('links', $in) ? $this->checkLinks($uid, $in['links']) : null;
        if (array_key_exists('subjectId', $in)) { $this->checkSubject($in['subjectId']); }
        $this->db->transaction(function () use ($uid, $id, $in, $links, $seen): void {
            $row = $this->db->one('SELECT updated_at FROM notes WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $uid]) ?? throw HttpException::notFound('Note not found.');
            if ($seen !== null && $seen !== Clock::iso($row['updated_at'])) { throw HttpException::conflict('EDIT_CONFLICT', 'This note changed since you opened it.'); }
            $set = ['updated_at = ?']; $p = [Clock::db()];
            foreach (['title' => 'title', 'content' => 'content', 'subjectId' => 'subject_id'] as $k => $col) { if (array_key_exists($k, $in)) { $set[] = "$col = ?"; $p[] = $in[$k]; } }
            if (array_key_exists('archived', $in)) { $set[] = $in['archived'] ? 'archived_at = COALESCE(archived_at, ?)' : 'archived_at = NULL'; if ($in['archived']) { $p[] = Clock::db(); } }
            $this->db->exec('UPDATE notes SET ' . implode(', ', $set) . ' WHERE id = ? AND user_id = ?', [...$p, $id, $uid]);
            if ($links !== null) {
                $this->db->exec('DELETE FROM note_links WHERE note_id = ?', [$id]);
                foreach ($links as [$t, $e]) { $this->db->exec('INSERT INTO note_links (note_id, entity_type, entity_id) VALUES (?,?,?)', [$id, $t, $e]); }
            }
        });
        return $this->get($uid, $id);
    }

    public function delete(string $uid, string $id): void
    {
        if ($this->db->exec('DELETE FROM notes WHERE id = ? AND user_id = ?', [$id, $uid]) === 0) { throw HttpException::notFound('Note not found.'); }
    }
}
