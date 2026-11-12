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
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Audit\AuditLog;

/** Bug reports and suggestions. Students see only their own entries; admins triage all (routes enforce the role). */
final class FeedbackController extends ApiController
{
    private const CATEGORIES = ['bug', 'content', 'quiz', 'design', 'feature_request', 'community', 'other'];

    public function __construct(private readonly Database $db, private readonly EventRecorder $events, private readonly AuditLog $audit) {}

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private static function present(array $f, bool $admin): array
    {
        return ['id' => $f['id'], 'category' => $f['category'], 'title' => $f['title'], 'message' => $f['message'], 'relatedType' => $f['related_type'], 'relatedId' => $f['related_id'], 'status' => $f['status'], 'createdAt' => Clock::iso($f['created_at']), 'reviewedAt' => Clock::iso($f['reviewed_at'])]
            + ($admin ? ['from' => ['id' => $f['user_id'], 'displayName' => $f['display_name']]] : []);
    }

    public function create(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['category' => ['type' => 'string', 'required' => true, 'enum' => self::CATEGORIES], 'title' => ['type' => 'string', 'trim' => true, 'required' => true, 'min' => 3, 'max' => 200],
            'message' => ['type' => 'string', 'trim' => true, 'required' => true, 'min' => 3, 'max' => 4000],
            'relatedType' => ['type' => 'string', 'max' => 50, 'regex' => '/^[a-z_]+$/', 'message' => 'Use a lowercase type like quiz or page.'], 'relatedId' => ['type' => 'string', 'max' => 64, 'regex' => '/^[A-Za-z0-9_\/.-]+$/', 'message' => 'Invalid reference.']]);
        if (isset($in['relatedId']) !== isset($in['relatedType'])) { throw HttpException::validation([['field' => 'relatedType', 'message' => 'Send relatedType and relatedId together.']]); }
        $id = Ids::uuidv7(); $now = Clock::db(); $uid = $this->me($r)->userId;
        $this->db->transaction(function () use ($id, $uid, $in, $now): void {
            $this->db->exec('INSERT INTO feedback (id, user_id, category, title, message, related_type, related_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)', [$id, $uid, $in['category'], $in['title'], $in['message'], $in['relatedType'] ?? null, $in['relatedId'] ?? null, $now, $now]);
            $this->events->record($uid, 'feedback_submitted', null, 'feedback', $id, ['category' => $in['category']]);
        });
        return Response::json(['feedback' => self::present($this->db->one('SELECT f.*, NULL AS display_name FROM feedback f WHERE f.id = ?', [$id]), false)], 201);
    }

    public function mine(Request $r): Response
    {
        $rows = $this->db->all('SELECT f.*, NULL AS display_name FROM feedback f WHERE f.user_id = ? ORDER BY f.created_at DESC, f.id LIMIT 100', [$this->me($r)->userId]);
        return Response::json(['feedback' => array_map(fn(array $f): array => self::present($f, false), $rows)]);
    }

    public function adminList(Request $r): Response
    {
        $q = Validator::query($r->query, self::PAGE + ['status' => ['type' => 'string', 'enum' => ['open', 'reviewing', 'resolved', 'dismissed']], 'category' => ['type' => 'string', 'enum' => self::CATEGORIES]]);
        [$page, $size] = self::paging($q);
        $w = ['1 = 1']; $p = [];
        foreach (['status' => 'f.status', 'category' => 'f.category'] as $k => $col) { if (isset($q[$k])) { $w[] = "$col = ?"; $p[] = $q[$k]; } }
        $where = implode(' AND ', $w);
        $rows = $this->db->all("SELECT f.*, u.display_name FROM feedback f JOIN users u ON u.id = f.user_id WHERE $where ORDER BY f.created_at DESC, f.id LIMIT ? OFFSET ?", [...$p, $size, ($page - 1) * $size]);
        return Response::json(['feedback' => array_map(fn(array $f): array => self::present($f, true), $rows), 'total' => (int) $this->db->value("SELECT COUNT(*) FROM feedback f WHERE $where", $p), 'page' => $page, 'pageSize' => $size]);
    }

    public function adminUpdate(Request $r, array $p): Response
    {
        $id = self::id($p);
        $in = Validator::validate($r->json(), ['status' => ['type' => 'string', 'required' => true, 'enum' => ['open', 'reviewing', 'resolved', 'dismissed']]]);
        $actor = $this->me($r);
        $f = $this->db->one('SELECT status FROM feedback WHERE id = ?', [$id]) ?? throw HttpException::notFound('Feedback not found.');
        $this->db->transaction(function () use ($id, $in, $actor, $f): void {
            $this->db->exec('UPDATE feedback SET status = ?, updated_at = ?, reviewed_at = ?, reviewed_by = ? WHERE id = ?', [$in['status'], Clock::db(), Clock::db(), $actor->userId, $id]);
            $this->audit->audit($actor->userId, 'feedback.status_changed', 'feedback', $id, ['from' => $f['status'], 'to' => $in['status']]);
        });
        return Response::json(['feedback' => ['id' => $id, 'status' => $in['status']]]);
    }
}
