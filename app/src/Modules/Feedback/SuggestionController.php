<?php
declare(strict_types=1);

namespace AryaHub\Modules\Feedback;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\ApiController;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;
use AryaHub\Modules\Audit\AuditLog;

/**
 * Suggestions and corrections for content (table content_suggestions, migration 011). Students see only their own; administrators
 * move them new -> accepted -> applied, or reject them. "applied" records that the administrator changed the content; nothing is
 * rewritten automatically. The text a person wrote never reaches analytics events, the audit log or an export.
 */
final class SuggestionController extends ApiController
{
    public const MIGRATION = '011_content_suggestions.sql';
    private const KINDS = ['missing', 'wrong', 'outdated', 'suggestion'];
    private const STATUSES = ['new', 'accepted', 'applied', 'rejected'];
    /** The only allowed moves. */
    private const NEXT = ['new' => ['accepted', 'rejected'], 'accepted' => ['applied', 'rejected'], 'applied' => [], 'rejected' => []];
    private const TARGETS = ['assignment' => 'assignments', 'exam' => 'exams', 'resource' => 'resources', 'quiz' => 'quizzes'];

    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    public static function available(Database $db): bool
    {
        return $db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    private function requireMigration(): void
    {
        if (!self::available($this->db)) { throw HttpException::conflict('MIGRATION_PENDING', 'Suggestions need database migration ' . self::MIGRATION . '.'); }
    }

    /** The title of the thing a suggestion is about, looked up now (null for general ones and removed content). */
    private function targetTitle(string $type, ?string $id): ?string
    {
        if ($id === null || !isset(self::TARGETS[$type])) { return null; }
        $title = $this->db->value('SELECT title FROM ' . self::TARGETS[$type] . ' WHERE id = ?', [$id]);
        return $title === null ? null : (string) $title;
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function present(array $s, bool $admin): array
    {
        return ['id' => $s['id'], 'targetType' => $s['target_type'], 'targetId' => $s['target_id'], 'targetTitle' => $this->targetTitle($s['target_type'], $s['target_id']),
                'kind' => $s['kind'], 'message' => $s['message'], 'status' => $s['status'], 'adminNote' => $s['admin_note'], 'createdAt' => Clock::iso($s['created_at'])]
            + ($admin ? ['from' => ['id' => $s['user_id'], 'displayName' => $s['display_name']]] : []);
    }

    public function create(Request $r): Response
    {
        $this->requireMigration();
        $in = Validator::validate($r->json(), [
            'kind' => ['type' => 'string', 'required' => true, 'enum' => self::KINDS],
            'targetType' => ['type' => 'string', 'required' => true, 'enum' => ['general', 'assignment', 'exam', 'resource', 'quiz']],
            'targetId' => ['type' => 'string', 'uuid' => true],
            'message' => ['type' => 'string', 'trim' => true, 'required' => true, 'min' => 3, 'max' => 1000],
        ]);
        $type = $in['targetType'];
        $target = $in['targetId'] ?? null;
        if (($type === 'general') !== ($target === null)) { throw HttpException::validation([['field' => 'targetId', 'message' => 'Send targetId for content, and none for a general suggestion.']]); }
        if ($target !== null && $this->db->one('SELECT 1 FROM ' . self::TARGETS[$type] . " WHERE id = ? AND status = 'published'", [$target]) === null) { throw HttpException::notFound('That content was not found.'); }
        $id = Ids::uuidv7(); $now = Clock::db();
        $this->db->exec('INSERT INTO content_suggestions (id, user_id, target_type, target_id, kind, message, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)',
            [$id, $this->me($r)->userId, $type, $target, $in['kind'], $in['message'], $now, $now]);
        return Response::json(['suggestion' => $this->present($this->db->one('SELECT * FROM content_suggestions WHERE id = ?', [$id]), false)], 201);
    }

    public function mine(Request $r): Response
    {
        $this->requireMigration();
        $rows = $this->db->all('SELECT * FROM content_suggestions WHERE user_id = ? ORDER BY created_at DESC, id LIMIT 100', [$this->me($r)->userId]);
        return Response::json(['suggestions' => array_map(fn(array $s): array => $this->present($s, false), $rows)]);
    }

    public function adminList(Request $r): Response
    {
        $this->requireMigration();
        $q = Validator::query($r->query, self::PAGE + ['status' => ['type' => 'string', 'enum' => self::STATUSES]]);
        [$page, $size] = self::paging($q);
        $where = isset($q['status']) ? 's.status = ?' : '1 = 1';
        $p = isset($q['status']) ? [$q['status']] : [];
        $rows = $this->db->all("SELECT s.*, u.display_name FROM content_suggestions s JOIN users u ON u.id = s.user_id WHERE $where ORDER BY s.created_at DESC, s.id LIMIT ? OFFSET ?", [...$p, $size, ($page - 1) * $size]);
        return Response::json(['suggestions' => array_map(fn(array $s): array => $this->present($s, true), $rows),
            'total' => (int) $this->db->value("SELECT COUNT(*) FROM content_suggestions s WHERE $where", $p), 'page' => $page, 'pageSize' => $size]);
    }

    public function adminUpdate(Request $r, array $p): Response
    {
        $this->requireMigration();
        $id = self::id($p);
        $in = Validator::validate($r->json(), ['status' => ['type' => 'string', 'required' => true, 'enum' => self::STATUSES], 'note' => ['type' => 'string', 'trim' => true, 'max' => 500]]);
        $actor = $this->me($r);
        $this->db->transaction(function () use ($id, $in, $actor): void {
            $s = $this->db->one('SELECT status FROM content_suggestions WHERE id = ? FOR UPDATE', [$id]) ?? throw HttpException::notFound('Suggestion not found.');
            if (!in_array($in['status'], self::NEXT[$s['status']], true)) { throw HttpException::conflict('INVALID_STATUS_CHANGE', 'That change is not possible from the current status.'); }
            $now = Clock::db();
            $this->db->exec('UPDATE content_suggestions SET status = ?, admin_note = COALESCE(?, admin_note), reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?',
                [$in['status'], ($in['note'] ?? '') === '' ? null : $in['note'], $actor->userId, $now, $now, $id]);
            $this->audit->audit($actor->userId, 'suggestion.status_changed', 'suggestion', $id, ['from' => $s['status'], 'to' => $in['status']]);
        });
        return Response::json(['suggestion' => ['id' => $id, 'status' => $in['status']]]);
    }
}
