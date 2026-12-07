<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;
use AryaHub\Modules\Audit\AuditLog;
use AryaHub\Modules\Auth\AuthService;
use AryaHub\Modules\Auth\PersonName;
use AryaHub\Modules\Auth\TemporaryPasswords;

/** Routes are registered with auth=admin, so the Kernel enforces the role before any method here runs. */
final class AdminController
{
    public function __construct(private readonly Database $db, private readonly AuthService $auth, private readonly AuditLog $audit, private readonly UserDeletion $deletion) {}

    private static function id(array $p): string
    {
        Validator::validate(['id' => $p['id'] ?? ''], ['id' => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        return $p['id'];
    }

    public function users(Request $req): Response
    {
        $q = Validator::query($req->query, [
            'q' => ['type' => 'string', 'trim' => true, 'max' => 100],
            'role' => ['type' => 'string', 'enum' => ['student', 'admin']],
            'accountStatus' => ['type' => 'string', 'enum' => ['active', 'suspended', 'disabled', 'pending']],
            'page' => ['type' => 'int', 'min' => 1], 'pageSize' => ['type' => 'int', 'min' => 1, 'max' => 100],
        ]);
        $page = $q['page'] ?? 1;
        $size = $q['pageSize'] ?? 25;
        $conds = [DeletedAccount::notDeleted('u.email')];   // the anonymised rows of deleted accounts are not people
        $params = [];
        if (($q['q'] ?? '') !== '') {
            $like = '%' . preg_replace('/[|%_]/', '|$0', $q['q']) . '%';   // '|' is the LIKE escape character
            $conds[] = "(u.email LIKE ? ESCAPE '|' OR u.display_name LIKE ? ESCAPE '|')";
            array_push($params, $like, $like);
        }
        foreach (['role' => 'u.role', 'accountStatus' => 'u.account_status'] as $key => $column) {
            if (isset($q[$key])) { $conds[] = "$column = ?"; $params[] = $q[$key]; }
        }
        $where = 'WHERE ' . implode(' AND ', $conds);
        $total = (int) $this->db->value("SELECT COUNT(*) FROM users u $where", $params);
        $rows = $this->db->all(
            "SELECT u.id, u.email, u.display_name, u.role, u.account_status, u.created_at, u.last_login_at,
                    (SELECT COUNT(*) FROM devices d WHERE d.user_id = u.id) AS device_count,
                    (SELECT COUNT(*) FROM devices d WHERE d.user_id = u.id AND d.status = 'flagged') AS flagged_device_count
               FROM users u $where ORDER BY u.created_at DESC, u.id DESC LIMIT ? OFFSET ?", [...$params, $size, ($page - 1) * $size]);
        return Response::json(['total' => $total, 'page' => $page, 'pageSize' => $size, 'users' => array_map(static fn(array $r): array => [
            'id' => $r['id'], 'email' => $r['email'], 'displayName' => $r['display_name'], 'role' => $r['role'], 'accountStatus' => $r['account_status'],
            'createdAt' => Clock::iso($r['created_at']), 'lastLoginAt' => Clock::iso($r['last_login_at']),
            'deviceCount' => $r['device_count'], 'flaggedDeviceCount' => $r['flagged_device_count'],
        ], $rows)]);
    }

    /** @param array<string, string> $p */
    /** One account for the admin: profile, what it has done, and whether it can be deleted. @param array<string, string> $p */
    public function user(Request $req, array $p): Response
    {
        $actor = $req->principal ?? throw HttpException::unauthorized();
        $id = self::id($p);
        $u = $this->db->one('SELECT id, email, display_name, role, account_status, created_at, last_login_at FROM users WHERE id = ? AND ' . DeletedAccount::notDeleted(), [$id])
            ?? throw HttpException::notFound('User not found.');
        $n = fn(string $sql): int => (int) $this->db->value($sql, [$id]);
        $blockers = [];
        if ($id === $actor->userId) { $blockers[] = 'self'; }
        if ($u['role'] !== 'student') { $blockers[] = 'not_student'; }
        // The preview of what a deletion would do is only meaningful for an account that can be deleted.
        $quizzes = $blockers === [] ? $this->deletion->classifyQuizzes($id) : ['delete' => [], 'keep' => []];
        $temporary = $this->auth->temporary->state($id);
        return Response::json(['user' => [
            'id' => $u['id'], 'email' => $u['email'], 'displayName' => $u['display_name'], 'role' => $u['role'], 'accountStatus' => $u['account_status'],
            'temporaryAccess' => ['available' => $this->auth->temporary->available() && $id !== $actor->userId, 'active' => $temporary !== null, 'expired' => $temporary['expired'] ?? false, 'expiresAt' => $temporary['expiresAt'] ?? null],
            'createdAt' => Clock::iso($u['created_at']), 'lastLoginAt' => Clock::iso($u['last_login_at']),
            'activity' => [
                'devices' => $n('SELECT COUNT(*) FROM devices WHERE user_id = ?'),
                'flaggedDevices' => $n("SELECT COUNT(*) FROM devices WHERE user_id = ? AND status = 'flagged'"),
                'quizAttempts' => $n('SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ?'),
                'submittedAttempts' => $n("SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ? AND status = 'submitted'"),
                'createdQuizzes' => $n('SELECT COUNT(*) FROM quizzes WHERE created_by = ?'),
                'publishedQuizzes' => $n('SELECT COUNT(*) FROM quizzes WHERE created_by = ? AND published_at IS NOT NULL'),
                'ratings' => $n('SELECT COUNT(*) FROM quiz_ratings WHERE user_id = ?'),
                'reports' => $n('SELECT COUNT(*) FROM quiz_reports WHERE reporter_user_id = ?'),
                'feedback' => $n('SELECT COUNT(*) FROM feedback WHERE user_id = ?'),
                'tasks' => $n('SELECT COUNT(*) FROM tasks WHERE user_id = ?'),
                'notes' => $n('SELECT COUNT(*) FROM notes WHERE user_id = ?'),
                'goals' => $n('SELECT COUNT(*) FROM goals WHERE user_id = ?'),
                'focusSessions' => $n('SELECT COUNT(*) FROM focus_sessions WHERE user_id = ?'),
                'badges' => $n('SELECT COUNT(*) FROM user_badges WHERE user_id = ?'),
                'xp' => $n('SELECT COALESCE(SUM(amount), 0) FROM xp_events WHERE user_id = ?'),
            ],
            'deletion' => ['allowed' => $blockers === [], 'blockers' => $blockers, 'quizzesDeleted' => count($quizzes['delete']), 'quizzesArchived' => count($quizzes['keep'])],
        ]]);
    }

    public function patchUser(Request $req, array $p): Response
    {
        $actor = $req->principal ?? throw HttpException::unauthorized();
        $id = self::id($p);
        $body = $req->json();
        if (is_array($body) && is_string($body['displayName'] ?? null)) { $body['displayName'] = PersonName::normalize($body['displayName']); }
        $patch = Validator::validate($body, ['displayName' => PersonName::rule(), 'role' => ['type' => 'string', 'enum' => ['student', 'admin']], 'accountStatus' => ['type' => 'string', 'enum' => ['active', 'suspended', 'disabled']]]);
        if ($patch === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        // Prevents the last admin from locking themselves (and everyone) out by accident.
        if ($id === $actor->userId) {
            throw new HttpException(403, 'CANNOT_MODIFY_SELF', 'Ask another administrator to change your own role or status.');
        }
        $before = $this->db->one('SELECT role, account_status, display_name FROM users WHERE id = ? AND ' . DeletedAccount::notDeleted(), [$id]);
        if ($before === null) { throw HttpException::notFound('User not found.'); }
        // A changed name needs a first and a last name; sending the current name back (an older one-word account) is not a change.
        $renamed = isset($patch['displayName']) && $patch['displayName'] !== PersonName::normalize($before['display_name']);
        if ($renamed && !PersonName::isFullName($patch['displayName'])) { throw HttpException::badRequest('FULL_NAME_REQUIRED', 'Enter a first name and a last name.'); }

        $this->db->transaction(function () use ($patch, $before, $id, $actor, $renamed): void {
            $now = Clock::db();
            if ($renamed) {
                $this->db->exec('UPDATE users SET display_name = ?, updated_at = ? WHERE id = ?', [$patch['displayName'], $now, $id]);
                $this->audit->audit($actor->userId, 'user.name_changed', 'user', $id);   // the names are personal data: never in the log
            }
            if (isset($patch['role']) && $patch['role'] !== $before['role']) {
                $this->db->exec('UPDATE users SET role = ?, updated_at = ? WHERE id = ?', [$patch['role'], $now, $id]);
                $this->audit->audit($actor->userId, 'user.role_changed', 'user', $id, ['from' => $before['role'], 'to' => $patch['role']]);
            }
            if (isset($patch['accountStatus']) && $patch['accountStatus'] !== $before['account_status']) {
                $this->db->exec('UPDATE users SET account_status = ?, updated_at = ? WHERE id = ?', [$patch['accountStatus'], $now, $id]);
                if ($patch['accountStatus'] !== 'active') { $this->auth->revokeSessions($id); }
                $this->audit->audit($actor->userId, 'user.status_changed', 'user', $id, ['from' => $before['account_status'], 'to' => $patch['accountStatus']]);
            }
        });
        $u = $this->db->one('SELECT id, email, display_name, role, account_status FROM users WHERE id = ?', [$id]);
        return Response::json(['user' => ['id' => $u['id'], 'email' => $u['email'], 'displayName' => $u['display_name'], 'role' => $u['role'], 'accountStatus' => $u['account_status']]]);
    }

    /** Deletes a student account completely. The body must hold the account's e-mail address again (and nothing else). @param array<string, string> $p */
    public function deleteUser(Request $req, array $p): Response
    {
        $actor = $req->principal ?? throw HttpException::unauthorized();
        $id = self::id($p);
        $in = Validator::validate($req->json(), ['confirmEmail' => ['type' => 'string', 'required' => true, 'max' => 254]]);
        $this->deletion->delete($actor, $id, $in['confirmEmail']);
        return Response::noContent();
    }

    /** Sets a temporary password. The answer is the only place it ever appears. @param array<string, string> $p */
    public function temporaryPassword(Request $req, array $p): Response
    {
        $actor = $req->principal ?? throw HttpException::unauthorized();
        $id = self::id($p);
        $in = Validator::validate($req->json(), ['password' => ['type' => 'string', 'min' => 12, 'max' => 128]]);
        if (!$this->auth->temporary->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'Temporary passwords need database migration ' . TemporaryPasswords::MIGRATION . '.'); }
        if ($id === $actor->userId) { throw new HttpException(403, 'CANNOT_MODIFY_SELF', 'Change your own password from your profile.'); }
        $u = $this->db->one('SELECT email, display_name FROM users WHERE id = ? AND ' . DeletedAccount::notDeleted(), [$id]) ?? throw HttpException::notFound('User not found.');
        $set = $this->db->transaction(function () use ($actor, $id, $u, $in): array {
            $set = $this->auth->setTemporaryPassword($id, $u['email'], $u['display_name'], $in['password'] ?? null);
            $this->audit->audit($actor->userId, 'user.temporary_password_set', 'user', $id);
            return $set;
        });
        return Response::json($set, 201);
    }

    public function devices(Request $req): Response
    {
        $q = Validator::query($req->query, ['status' => ['type' => 'string', 'enum' => ['recognized', 'flagged', 'revoked']]]);
        $status = $q['status'] ?? null;
        $rows = $this->db->all(
            'SELECT d.id, d.status, d.device_type, d.browser_family, d.operating_system, d.first_seen_at, d.last_seen_at, u.id AS user_id, u.email, u.display_name
               FROM devices d JOIN users u ON u.id = d.user_id WHERE (? IS NULL OR d.status = ?) ORDER BY d.last_seen_at DESC LIMIT 200', [$status, $status]);
        return Response::json(['devices' => array_map(static fn(array $r): array => [
            'id' => $r['id'], 'status' => $r['status'], 'type' => $r['device_type'], 'browser' => $r['browser_family'], 'os' => $r['operating_system'],
            'firstSeenAt' => Clock::iso($r['first_seen_at']), 'lastSeenAt' => Clock::iso($r['last_seen_at']),
            'user' => ['id' => $r['user_id'], 'email' => $r['email'], 'displayName' => $r['display_name']],
        ], $rows)]);
    }

    /** @param array<string, string> $p */
    public function patchDevice(Request $req, array $p): Response
    {
        $actor = $req->principal ?? throw HttpException::unauthorized();
        $id = self::id($p);
        $in = Validator::validate($req->json(), ['status' => ['type' => 'string', 'required' => true, 'enum' => ['recognized', 'revoked']]]);
        $dev = $this->db->one('SELECT user_id, status FROM devices WHERE id = ?', [$id]);
        if ($dev === null) { throw HttpException::notFound('Device not found.'); }
        $this->db->transaction(function () use ($in, $id, $dev, $actor): void {
            $this->db->exec('UPDATE devices SET status = ? WHERE id = ?', [$in['status'], $id]);
            if ($in['status'] === 'revoked') {
                $this->db->exec('UPDATE sessions SET revoked_at = ? WHERE device_id = ? AND revoked_at IS NULL', [Clock::db(), $id]);
            }
            $this->audit->security($dev['user_id'], $in['status'] === 'revoked' ? 'device_revoked' : 'device_restored', $id);
            $this->audit->audit($actor->userId, 'device.' . $in['status'], 'device', $id, ['from' => $dev['status']]);
        });
        return Response::json(['device' => ['id' => $id, 'status' => $in['status']]]);
    }
}
