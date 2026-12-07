<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Http\Principal;
use AryaHub\Core\Clock;
use AryaHub\Core\Config;
use AryaHub\Core\Crypto;
use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;
use AryaHub\Http\HttpException;
use AryaHub\Security\Passwords;
use AryaHub\Core\Ids;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Audit\AuditLog;

/** Behaviour ported 1:1 from the Node prototype (reference/node-prototype/src/modules/auth/service.ts); every rule has a test. */
final class AuthService
{
    private const TOUCH_INTERVAL = 300;            // seconds between last_seen writes
    private const LOGIN_FAILURE_LIMIT = 10;
    private const LOGIN_FAILURE_WINDOW_MIN = 15;
    private const RESET_TOKEN_MINUTES = 60;
    private const COMMON = ['password12', 'password123', '1234567890', 'qwertyuiop', 'iloveyou12', 'letmein123', 'admin12345'];

    private ?string $dummy = null;
    public readonly TemporaryPasswords $temporary;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly DeviceService $devices,
        private readonly AuditLog $audit,
        private readonly EventRecorder $events,
        private readonly Mailer $mailer,
        private readonly Passwords $passwords,
    ) { $this->temporary = new TemporaryPasswords($db); }

    public function assertPasswordAcceptable(string $password, ?string $email = null, ?string $displayName = null): void
    {
        $lower = mb_strtolower($password);
        if (in_array($lower, self::COMMON, true) || preg_match('/^(.)\1+$/su', $password)) {
            throw HttpException::badRequest('WEAK_PASSWORD', 'That password is too easy to guess. Choose something less common.');
        }
        if ($email !== null && $lower === mb_strtolower($email)) {
            throw HttpException::badRequest('WEAK_PASSWORD', 'Your password cannot be your email address.');
        }
        if ($displayName !== null && $lower === mb_strtolower($displayName)) {
            throw HttpException::badRequest('WEAK_PASSWORD', 'Your password cannot be your name.');
        }
    }

    /**
     * @param array{email: string, password: string, displayName: string, inviteCode?: string} $in
     * @param array{deviceCookie: ?string, userAgent: ?string} $client
     * @return array{sessionToken: string, deviceCookie: string, user: array<string, mixed>}
     */
    /** What a new account starts with (the column defaults of the schema are 'en' and 'UTC'; existing accounts keep their values). */
    public const DEFAULT_LANGUAGE = 'fa';
    public const DEFAULT_TIMEZONE = 'Asia/Tehran';

    public function register(array $in, array $client): array
    {
        $invite = $this->config->inviteCode();
        if ($invite !== null && !(isset($in['inviteCode']) && hash_equals(Crypto::sha256($invite), Crypto::sha256($in['inviteCode'])))) {
            throw HttpException::forbidden('A valid invite code is required to register.');
        }
        if (\AryaHub\Modules\Admin\DeletedAccount::isDeletedEmail($in['email'])) { throw HttpException::validation([['field' => 'email', 'message' => 'This e-mail domain is reserved.']]); }
        $this->assertPasswordAcceptable($in['password'], $in['email'], $in['displayName']);
        $hash = $this->passwords->hash($in['password']);

        try {
            return $this->db->transaction(function () use ($in, $client, $hash): array {
                if ($this->db->one('SELECT 1 FROM users WHERE email = ?', [$in['email']]) !== null) {
                    throw HttpException::conflict('EMAIL_TAKEN', 'An account with this email already exists.');
                }
                $id = Ids::uuidv7();
                $now = Clock::db();
                $this->db->exec('INSERT INTO users (id, analytics_id, email, password_hash, display_name, created_at, updated_at, last_login_at) VALUES (?,?,?,?,?,?,?,?)',
                    [$id, Ids::uuidv7(), $in['email'], $hash, $in['displayName'], $now, $now, $now]);
                $this->db->exec('INSERT INTO user_preferences (user_id, language, timezone, updated_at) VALUES (?,?,?,?)', [$id, self::DEFAULT_LANGUAGE, self::DEFAULT_TIMEZONE, $now]);
                $this->db->exec('INSERT INTO group_memberships (id, group_id, user_id, joined_at) VALUES (?,?,?,?)', [Ids::uuidv7(), $this->ensureDefaultGroup(), $id, $now]);
                $device = $this->devices->register($id, $client['deviceCookie'], $client['userAgent'], $this->config->maxRecognizedDevices());
                $session = $this->createSession($id, $device['deviceId']);
                $this->events->record($id, 'signup_completed', $session['id']);
                return ['sessionToken' => $session['token'], 'deviceCookie' => $device['cookie'], 'user' => $this->getUser($id)];
            });
        } catch (DatabaseException $e) {
            if ($e->isDuplicateKey()) {   // a concurrent registration won the race on the UNIQUE email key
                throw HttpException::conflict('EMAIL_TAKEN', 'An account with this email already exists.');
            }
            throw $e;
        }
    }

    /**
     * @param array{email: string, password: string} $in
     * @param array{deviceCookie: ?string, userAgent: ?string} $client
     * @return array{sessionToken: string, deviceCookie: string, user: array<string, mixed>}
     */
    public function login(array $in, array $client): array
    {
        $row = $this->userRow('u.email = ?', [$in['email']]);

        if ($row !== null) {
            $since = Clock::plus('-' . self::LOGIN_FAILURE_WINDOW_MIN . ' minutes');
            $n = (int) $this->db->value("SELECT COUNT(*) FROM security_events WHERE user_id = ? AND event_type = 'login_failed' AND created_at > ?", [$row['id'], $since]);
            if ($n >= self::LOGIN_FAILURE_LIMIT) {
                throw new HttpException(429, 'TOO_MANY_ATTEMPTS', 'Too many failed sign-in attempts. Wait a few minutes and try again.');
            }
        }
        // Verifying against a dummy hash when the account does not exist keeps response time similar either way.
        $ok = $this->passwords->verify($in['password'], $row['password_hash'] ?? $this->dummyHash());
        if ($row === null || !$ok) {
            $this->audit->security($row['id'] ?? null, 'login_failed');
            throw new HttpException(401, 'INVALID_CREDENTIALS', 'Email or password is incorrect.');
        }
        if ($row['account_status'] !== 'active') {
            $this->audit->security($row['id'], 'login_blocked', null, ['reason' => 'account_' . $row['account_status']]);
            throw new HttpException(403, 'ACCOUNT_INACTIVE', 'This account is not active. Contact your administrator.');
        }
        if (($this->temporary->state($row['id'])['expired'] ?? false) === true) {   // said only to someone who knows the password
            $this->audit->security($row['id'], 'login_blocked', null, ['reason' => 'temporary_password_expired']);
            throw new HttpException(403, 'TEMP_PASSWORD_EXPIRED', 'This temporary password has expired. Ask the administrator for a new one.');
        }
        if ($this->passwords->needsRehash($row['password_hash'])) {
            $this->db->exec('UPDATE users SET password_hash = ? WHERE id = ?', [$this->passwords->hash($in['password']), $row['id']]);
        }

        $grant = $this->db->transaction(function () use ($row, $client): ?array {
            // Locking the account row first puts concurrent sign-ins of one account in a line; the role is read under that lock.
            $role = $this->db->value('SELECT role FROM users WHERE id = ? FOR UPDATE', [$row['id']]);
            $device = $this->devices->register($row['id'], $client['deviceCookie'], $client['userAgent'], $this->config->maxRecognizedDevices());
            if ($device['status'] === 'revoked') {
                $this->audit->security($row['id'], 'login_blocked', $device['deviceId'], ['reason' => 'device_revoked']);
                return null;   // commit the audit trail, then reject below
            }
            if ($role === 'student') { $this->replaceSessions($row['id']); }   // one active device per student: the newest sign-in wins
            $session = $this->createSession($row['id'], $device['deviceId']);
            $this->db->exec('UPDATE users SET last_login_at = ? WHERE id = ?', [Clock::db(), $row['id']]);
            $this->events->record($row['id'], 'login_completed', $session['id'], null, null, ['deviceNew' => $device['isNew']]);
            return ['sessionToken' => $session['token'], 'deviceCookie' => $device['cookie'], 'user' => $this->publicUser($row)];
        });
        if ($grant === null) {
            throw new HttpException(403, 'DEVICE_REVOKED', 'This device has been blocked. Contact your administrator.');
        }
        return $grant;
    }

    /** Role and status are read fresh on every request, so admin changes apply immediately. */
    public function resolveSession(string $token): ?Principal
    {
        $r = $this->db->one(
            'SELECT s.id AS session_id, s.device_id, s.created_at AS session_created, s.last_seen_at, s.expires_at,
                    u.id, u.email, u.display_name, u.role, u.account_status, d.status AS device_status
               FROM sessions s JOIN users u ON u.id = s.user_id JOIN devices d ON d.id = s.device_id
              WHERE s.token_hash = ? AND s.revoked_at IS NULL', [Crypto::sha256($token)]);
        if ($r === null) {
            return null;
        }
        $now = Clock::now()->getTimestamp();
        if (Clock::ts($r['expires_at']) <= $now || Clock::ts(Clock::plus('+' . $this->config->sessionMaxDays() . ' days', $r['session_created'])) <= $now) {
            return null;
        }
        if ($r['account_status'] !== 'active' || $r['device_status'] === 'revoked') {
            return null;
        }
        if ($now - Clock::ts($r['last_seen_at']) > self::TOUCH_INTERVAL) {
            $this->db->exec('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id = ?', [Clock::db(), $this->expiryFor($r['session_created']), $r['session_id']]);
            $this->db->exec('UPDATE devices SET last_seen_at = ? WHERE id = ?', [Clock::db(), $r['device_id']]);
        }
        $temporary = $this->temporary->state($r['id']);
        if ($temporary !== null && $temporary['expired']) {
            return null;
        }
        return new Principal($r['id'], $r['role'], $r['session_id'], $r['device_id'], $r['email'], $r['display_name'], $r['account_status'], $temporary !== null);
    }

    /** True when this token's session was closed because the student signed in again (so the holder can be told why). */
    public function wasReplaced(string $token): bool
    {
        $s = $this->db->one('SELECT id, user_id FROM sessions WHERE token_hash = ? AND revoked_at IS NOT NULL', [Crypto::sha256($token)]);
        return $s !== null && $this->db->value("SELECT 1 FROM security_events WHERE user_id = ? AND event_type = 'session_revoked'
            AND JSON_VALUE(metadata, '$.reason') = 'replaced' AND JSON_VALUE(metadata, '$.sessionId') = ? LIMIT 1", [$s['user_id'], $s['id']]) !== null;
    }

    /** Closes every live session of the account. Call inside the sign-in transaction, before the new session is created. */
    private function replaceSessions(string $userId): void
    {
        $now = Clock::db();
        $live = $this->db->all('SELECT id, device_id FROM sessions WHERE user_id = ? AND revoked_at IS NULL AND expires_at > ? FOR UPDATE', [$userId, $now]);
        foreach ($live as $s) {
            $this->db->exec('UPDATE sessions SET revoked_at = ? WHERE id = ?', [$now, $s['id']]);
            $this->audit->security($userId, 'session_revoked', $s['device_id'], ['reason' => 'replaced', 'sessionId' => $s['id']]);
        }
    }

    public function logout(Principal $a): void
    {
        $this->db->transaction(function () use ($a): void {
            $this->db->exec('UPDATE sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [Clock::db(), $a->sessionId]);
            $this->events->record($a->userId, 'logout_completed', $a->sessionId);
        });
    }

    /** @return array<string, mixed> */
    public function getUser(string $userId): array
    {
        $row = $this->userRow('u.id = ?', [$userId]);
        return $row === null ? throw HttpException::notFound('Account not found.') : $this->publicUser($row);
    }

    /** @param array{displayName?: string, timezone?: string, language?: string, showOnLeaderboard?: bool} $patch @return array<string, mixed> */
    public function updateProfile(string $userId, array $patch): array
    {
        $this->db->transaction(function () use ($userId, $patch): void {
            $now = Clock::db();
            if (isset($patch['displayName'])) { $this->db->exec('UPDATE users SET display_name = ?, updated_at = ? WHERE id = ?', [$patch['displayName'], $now, $userId]); }
            if (isset($patch['timezone'])) { $this->db->exec('UPDATE user_preferences SET timezone = ?, updated_at = ? WHERE user_id = ?', [$patch['timezone'], $now, $userId]); }
            if (isset($patch['showOnLeaderboard'])) { $this->db->exec('UPDATE user_preferences SET show_on_leaderboard = ?, updated_at = ? WHERE user_id = ?', [$patch['showOnLeaderboard'] ? 1 : 0, $now, $userId]); }
            if (isset($patch['language'])) { $this->db->exec('UPDATE user_preferences SET language = ?, updated_at = ? WHERE user_id = ?', [$patch['language'], $now, $userId]); }
        });
        return $this->getUser($userId);
    }

    /** @return list<array<string, mixed>> */
    public function listSessions(Principal $a): array
    {
        $rows = $this->db->all(
            'SELECT s.id, s.created_at, s.last_seen_at, d.id AS device_id, d.device_type, d.browser_family, d.operating_system, d.status AS device_status
               FROM sessions s JOIN devices d ON d.id = s.device_id
              WHERE s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > ? ORDER BY s.last_seen_at DESC', [$a->userId, Clock::db()]);
        return array_map(static fn(array $r): array => [
            'id' => $r['id'], 'current' => $r['id'] === $a->sessionId, 'createdAt' => Clock::iso($r['created_at']), 'lastSeenAt' => Clock::iso($r['last_seen_at']),
            'device' => ['id' => $r['device_id'], 'type' => $r['device_type'], 'browser' => $r['browser_family'], 'os' => $r['operating_system'], 'status' => $r['device_status']],
        ], $rows);
    }

    /** Users can only revoke their own sessions; anything else looks like "not found" (no existence leak). */
    public function revokeOwnSession(Principal $a, string $sessionId): void
    {
        $n = $this->db->exec('UPDATE sessions SET revoked_at = ? WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [Clock::db(), $sessionId, $a->userId]);
        if ($n === 0) {
            throw HttpException::notFound('Session not found.');
        }
        $this->audit->security($a->userId, 'session_revoked', null, ['self' => $sessionId === $a->sessionId]);
    }

    public function revokeSessions(string $userId, ?string $exceptSessionId = null): int
    {
        return $this->db->exec('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL AND NOT (id <=> ?)', [Clock::db(), $userId, $exceptSessionId]);
    }

    public function changePassword(Principal $a, string $current, string $new): void
    {
        $row = $this->db->one('SELECT password_hash, email, display_name FROM users WHERE id = ?', [$a->userId]);
        if ($row === null || !$this->passwords->verify($current, $row['password_hash'])) {
            throw new HttpException(403, 'WRONG_PASSWORD', 'Your current password is incorrect.');
        }
        if ($this->temporary->state($a->userId) !== null && $this->passwords->verify($new, $row['password_hash'])) {
            throw HttpException::badRequest('SAME_AS_TEMPORARY', 'Choose a password different from the temporary one.');
        }
        $this->assertPasswordAcceptable($new, $row['email'], $row['display_name']);
        $hash = $this->passwords->hash($new);
        $this->db->transaction(function () use ($a, $hash): void {
            $this->temporary->clear($a->userId);
            $this->db->exec('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, Clock::db(), $a->userId]);
            $revoked = $this->revokeSessions($a->userId, $a->sessionId);
            $this->audit->security($a->userId, 'password_changed', $a->deviceId, ['otherSessionsRevoked' => $revoked]);
        });
    }

    /**
     * Always succeeds from the caller's view so it cannot be used to discover which emails have accounts.
     * $basePath is the install prefix ('' or e.g. '/learning', from Request::$basePath): the host always comes from config.
     */
    public function requestPasswordReset(string $email, string $basePath = ''): void
    {
        if (!$this->config->passwordResetEmail()) { return; }   // no e-mail is sent: the administrator sets a temporary password instead
        if (preg_match('#^(/[A-Za-z0-9._~-]+)*$#', $basePath) !== 1) { $basePath = ''; }
        $user = $this->db->one("SELECT id FROM users WHERE email = ? AND account_status = 'active'", [$email]);
        if ($user === null) {
            return;
        }
        $token = Crypto::token(32);
        $now = Clock::db();
        $this->db->transaction(function () use ($user, $token, $now): void {
            $this->db->exec('UPDATE password_reset_tokens SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [$now, $user['id']]);   // only the newest link works
            $this->db->exec('INSERT INTO password_reset_tokens (id, user_id, token_hash, created_at, expires_at) VALUES (?,?,?,?,?)',
                [Ids::uuidv7(), $user['id'], Crypto::sha256($token), $now, Clock::plus('+' . self::RESET_TOKEN_MINUTES . ' minutes', $now)]);
            $this->audit->security($user['id'], 'password_reset_requested');
        });
        $this->mailer->sendPasswordReset($email, $this->config->appUrl() . $basePath . '/reset-password?token=' . $token);
    }

    public function resetPassword(string $token, string $password): void
    {
        $invalid = static fn(): HttpException => new HttpException(400, 'INVALID_RESET_TOKEN', 'This reset link is invalid or has expired. Request a new one.');
        $tok = $this->db->one(
            "SELECT t.id, t.user_id, u.email, u.display_name FROM password_reset_tokens t JOIN users u ON u.id = t.user_id
              WHERE t.token_hash = ? AND t.used_at IS NULL AND t.expires_at > ? AND u.account_status = 'active'", [Crypto::sha256($token), Clock::db()]);
        if ($tok === null) {
            throw $invalid();
        }
        $this->assertPasswordAcceptable($password, $tok['email'], $tok['display_name']);
        $hash = $this->passwords->hash($password);
        $this->db->transaction(function () use ($tok, $hash, $invalid): void {
            // The conditional update makes the token single-use even under concurrent requests.
            if ($this->db->exec('UPDATE password_reset_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL', [Clock::db(), $tok['id']]) === 0) {
                throw $invalid();
            }
            $this->db->exec('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, Clock::db(), $tok['user_id']]);
            $this->temporary->clear($tok['user_id']);
            $this->revokeSessions($tok['user_id']);
            $this->audit->security($tok['user_id'], 'password_reset_completed');
        });
    }

    /**
     * Replaces the account's password with a temporary one and closes all its sessions. The caller has checked that it may.
     * The plain password is returned once and is never stored or logged. @return array{password: string, expiresAt: string}
     */
    public function setTemporaryPassword(string $userId, string $email, string $displayName, ?string $chosen): array
    {
        $password = $chosen ?? TemporaryPasswords::generate();
        $this->assertPasswordAcceptable($password, $email, $displayName);
        $hash = $this->passwords->hash($password);
        $expiresAt = $this->db->transaction(function () use ($userId, $hash): string {
            $this->db->exec('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, Clock::db(), $userId]);
            $this->db->exec('UPDATE password_reset_tokens SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [Clock::db(), $userId]);
            $this->revokeSessions($userId);
            return $this->temporary->mark($userId);
        });
        return ['password' => $password, 'expiresAt' => $expiresAt];
    }

    /** Operator-only (installer, CLI scripts). Not exposed over HTTP. @return array{id: string, created: bool} */
    public function provisionUser(string $email, string $password, string $displayName, string $role): array
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Enter a valid email address.');
        }
        $existing = $this->db->one('SELECT id FROM users WHERE email = ?', [$email]);
        if ($existing !== null) {
            $this->db->exec('UPDATE users SET role = ?, updated_at = ? WHERE id = ?', [$role, Clock::db(), $existing['id']]);
            return ['id' => $existing['id'], 'created' => false];
        }
        if (mb_strlen($password) < 10) {
            throw new \InvalidArgumentException('Password must be at least 10 characters.');
        }
        try { $this->assertPasswordAcceptable($password, $email, $displayName); } catch (HttpException $e) { throw new \InvalidArgumentException($e->getMessage()); }
        $hash = $this->passwords->hash($password);
        $id = Ids::uuidv7();
        $now = Clock::db();
        $this->db->transaction(function () use ($id, $email, $hash, $displayName, $role, $now): void {
            $this->db->exec('INSERT INTO users (id, analytics_id, email, password_hash, display_name, role, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)', [$id, Ids::uuidv7(), $email, $hash, $displayName, $role, $now, $now]);
            $this->db->exec('INSERT INTO user_preferences (user_id, language, timezone, updated_at) VALUES (?,?,?,?)', [$id, self::DEFAULT_LANGUAGE, self::DEFAULT_TIMEZONE, $now]);
            $this->db->exec('INSERT INTO group_memberships (id, group_id, user_id, joined_at) VALUES (?,?,?,?)', [Ids::uuidv7(), $this->ensureDefaultGroup(), $id, $now]);
        });
        return ['id' => $id, 'created' => true];
    }

    public function purgeExpired(): void
    {
        $cutoff = Clock::plus('-7 days');
        $this->db->exec('DELETE FROM sessions WHERE expires_at < ? OR revoked_at < ?', [$cutoff, $cutoff]);
        $this->db->exec('DELETE FROM password_reset_tokens WHERE expires_at < ?', [Clock::plus('-1 day')]);
    }

    // ---- internals ----

    private function dummyHash(): string
    {
        return $this->dummy ??= $this->passwords->hash('not-a-real-password');
    }

    private function ensureDefaultGroup(): string
    {
        $id = $this->db->value('SELECT id FROM user_groups WHERE name = ?', [$this->config->defaultGroupName()]);
        if ($id !== null) {
            return (string) $id;
        }
        $id = Ids::uuidv7();
        $now = Clock::db();
        $this->db->exec('INSERT INTO user_groups (id, name, created_at, updated_at) VALUES (?,?,?,?)', [$id, $this->config->defaultGroupName(), $now, $now]);
        return $id;
    }

    private function expiryFor(string $createdAt): string
    {
        $idle = Clock::plus('+' . $this->config->sessionIdleDays() . ' days');
        $max = Clock::plus('+' . $this->config->sessionMaxDays() . ' days', $createdAt);
        return min($idle, $max);   // same fixed-width format, so string comparison orders correctly
    }

    /** @return array{id: string, token: string} */
    private function createSession(string $userId, string $deviceId): array
    {
        $token = Crypto::token(32);
        $id = Ids::uuidv7();
        $now = Clock::db();
        $this->db->exec('INSERT INTO sessions (id, user_id, device_id, token_hash, created_at, last_seen_at, expires_at) VALUES (?,?,?,?,?,?,?)',
            [$id, $userId, $deviceId, Crypto::sha256($token), $now, $now, $this->expiryFor($now)]);
        return ['id' => $id, 'token' => $token];
    }

    /** @param array<int, mixed> $params @return array<string, mixed>|null */
    private function userRow(string $where, array $params): ?array
    {
        return $this->db->one("SELECT u.id, u.email, u.password_hash, u.display_name, u.role, u.account_status, u.created_at, p.language, p.timezone, p.show_on_leaderboard
            FROM users u LEFT JOIN user_preferences p ON p.user_id = u.id WHERE $where", $params);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function publicUser(array $r): array
    {
        return [
            'id' => $r['id'], 'email' => $r['email'], 'displayName' => $r['display_name'], 'role' => $r['role'], 'accountStatus' => $r['account_status'],
            'createdAt' => Clock::iso($r['created_at']), 'mustChangePassword' => $this->temporary->state($r['id']) !== null, 'preferences' => ['language' => $r['language'] ?? 'en', 'timezone' => $r['timezone'] ?? 'UTC', 'showOnLeaderboard' => (int) ($r['show_on_leaderboard'] ?? 1) === 1],
        ];
    }
}
