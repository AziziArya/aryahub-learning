<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Clock;
use AryaHub\Http\Request;
use AryaHub\Security\Passwords;

/** Business rules ported from the Node prototype's auth suite, plus PHP/MariaDB specifics. */
final class AuthTest extends ApiTestCase
{
    public function testRegisterCreatesAccountSessionAndSafeCookies(): void
    {
        $c = $this->client();
        $r = $c->register('ada@example.test', 'Ada Lovelace');
        $u = $this->json($r, 201)['user'];
        $this->assertSame('student', $u['role']);
        $this->assertFalse(isset($u['passwordHash']) || isset($u['password_hash']) || isset($u['analytics_id']));
        $this->assertSame('Ada Lovelace', $this->json($c->get('/api/auth/me'))['user']['displayName']);
        $names = array_column($r->cookies, 'name');
        $this->assertTrue(in_array('ah_session', $names, true) && in_array('ah_device', $names, true));
        foreach ($r->cookies as $ck) { $this->assertTrue($ck['options']['httponly']); $this->assertSame('Lax', $ck['options']['samesite']); }
        $row = $this->db->one('SELECT password_hash FROM users WHERE email = ?', ['ada@example.test']);
        $this->assertTrue(str_starts_with($row['password_hash'], '$argon2id$') || str_starts_with($row['password_hash'], 'bcrypt-sha256$'));
        $this->assertNotContains(self::PW, $row['password_hash']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM sessions WHERE token_hash = ?', [$c->jar['ah_session']]), 'the raw session token is never stored');
    }

    public function testRegistrationRules(): void
    {
        $c = $this->client();
        $this->assertSame(403, $c->post('/api/auth/register', ['email' => 'a@example.test', 'password' => self::PW, 'displayName' => 'A Tester'])->status, 'invite required');
        $this->assertSame(403, $c->post('/api/auth/register', ['email' => 'a@example.test', 'password' => self::PW, 'displayName' => 'A Tester', 'inviteCode' => 'nope'])->status);
        $this->student('dup@example.test');
        $dup = $this->client()->register('DUP@example.test');
        $this->assertSame('EMAIL_TAKEN', $this->json($dup, 409)['error']['code']);
        $this->assertSame('VALIDATION_ERROR', $this->json($this->client()->post('/api/auth/register', ['email' => 's@example.test', 'password' => 'short', 'displayName' => 'S Tester', 'inviteCode' => 'invite-123']), 400)['error']['code']);
        $this->assertSame('WEAK_PASSWORD', $this->json($this->client()->post('/api/auth/register', ['email' => 'c@example.test', 'password' => 'password123', 'displayName' => 'C Tester', 'inviteCode' => 'invite-123']), 400)['error']['code']);
        $esc = $this->client()->post('/api/auth/register', ['email' => 'e@example.test', 'password' => self::PW, 'displayName' => 'E Tester', 'inviteCode' => 'invite-123', 'role' => 'admin']);
        $this->assertSame(400, $esc->status, 'unknown fields such as role must be rejected, not ignored');
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM users WHERE email = 'e@example.test'"));
    }

    public function testRegistrationCanBeOpenWhenNoInviteConfigured(): void
    {
        $this->boot(['registration_invite_code' => '']);
        $this->assertSame(201, $this->client()->post('/api/auth/register', ['email' => 'o@example.test', 'password' => self::PW, 'displayName' => 'O Tester'])->status);
    }

    public function testLoginFailuresAreIndistinguishableAndLogoutKillsTheSession(): void
    {
        $this->student('lin@example.test');
        $c = $this->client();
        $bad = $c->login('lin@example.test', 'wrong password here');
        $unknown = $c->login('ghost@example.test');
        $this->assertSame(401, $bad->status);
        $this->assertSame($bad->body, $unknown->body);
        $this->assertSame(200, $c->login('lin@example.test')->status);
        $stolen = $c->jar;
        $this->assertSame(204, $c->post('/api/auth/logout')->status);
        $this->assertSame(401, $c->get('/api/auth/me')->status);
        $replay = $this->client(); $replay->jar = $stolen;
        $this->assertSame(401, $replay->get('/api/auth/me')->status, 'a copied cookie must not work after logout');
        $this->assertSame(204, $this->client()->post('/api/auth/logout')->status, 'logout is idempotent');
    }

    public function testFailedLoginThrottleBlocksTheAccount(): void
    {
        $this->student('thr@example.test');
        $c = $this->client();
        for ($i = 0; $i < 10; $i++) { $this->assertSame(401, $c->login('thr@example.test', "bad password $i")->status); }
        $this->assertSame('TOO_MANY_ATTEMPTS', $this->json($c->login('thr@example.test'), 429)['error']['code']);
    }

    public function testRolesAreEnforcedOnTheServerAndReadFromTheDatabase(): void
    {
        $this->assertSame(401, $this->client()->get('/api/admin/users')->status);
        $stu = $this->student('stu@example.test');
        $this->assertSame(403, $stu->get('/api/admin/users')->status);
        $this->assertSame(403, $stu->get('/api/admin/devices')->status);
        $this->assertSame(403, $stu->patch('/api/admin/users/' . $this->userId('stu@example.test'), ['role' => 'admin'])->status);
        $this->assertSame('student', $this->db->value("SELECT role FROM users WHERE email = 'stu@example.test'"));
        $adm = $this->admin();
        $this->assertSame(1, $this->json($adm->get('/api/admin/users?q=stu'))['total']);
        $this->db->exec("UPDATE users SET role = 'student' WHERE email = 'admin@example.test'");
        $this->assertSame(403, $adm->get('/api/admin/users')->status, 'a demotion applies on the very next request');
    }

    public function testAdminActionsAreAuditedAndSelfLockoutIsPrevented(): void
    {
        $adm = $this->admin(); $stu = $this->student('stu@example.test'); $sid = $this->userId('stu@example.test');
        $this->assertSame('CANNOT_MODIFY_SELF', $this->json($adm->patch('/api/admin/users/' . $this->userId('admin@example.test'), ['accountStatus' => 'suspended']), 403)['error']['code']);
        $this->assertSame(200, $adm->patch("/api/admin/users/$sid", ['accountStatus' => 'suspended'])->status);
        $this->assertSame(401, $stu->get('/api/auth/me')->status, 'suspension ends existing sessions');
        $this->assertSame('ACCOUNT_INACTIVE', $this->json($this->client()->login('stu@example.test'), 403)['error']['code']);
        $a = $this->db->all("SELECT action, metadata FROM audit_log WHERE entity_id = ?", [$sid]);
        $this->assertSame('user.status_changed', $a[0]['action']);
        $this->assertSame(['from' => 'active', 'to' => 'suspended'], json_decode($a[0]['metadata'], true));
        $this->assertSame(400, $adm->patch("/api/admin/users/$sid", ['role' => 'superuser'])->status);
        $this->assertSame(404, $adm->patch('/api/admin/users/00000000-0000-4000-8000-000000000000', ['role' => 'admin'])->status);
    }

    public function testDevicePolicyFlagsAThirdDeviceButOnlyAdminRevocationBlocks(): void
    {
        $adm = $this->admin();
        $d1 = $this->client('10.0.0.1', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36'); $d1->register('share@example.test');
        $d2 = $this->client('10.0.0.2', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile Safari/604.1');
        $this->assertSame(200, $d2->login('share@example.test')->status);
        $d3 = $this->client('10.0.0.3', 'Mozilla/5.0 (Linux; Android 14; Pixel) Mobile Chrome/120.0');
        $this->assertSame(200, $d3->login('share@example.test')->status, 'a third device is flagged, not locked out');
        $uid = $this->userId('share@example.test');
        $rows = $this->db->all('SELECT status, device_type, operating_system FROM devices WHERE user_id = ? ORDER BY first_seen_at', [$uid]);
        $this->assertSame(['recognized', 'recognized', 'flagged'], array_column($rows, 'status'));
        $this->assertSame(['Windows', 'iOS', 'Android'], array_column($rows, 'operating_system'));
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM security_events WHERE user_id = ? AND event_type = 'device_flagged'", [$uid]));
        $this->assertSame(200, $d3->login('share@example.test')->status);
        $this->assertSame(3, $this->count('SELECT COUNT(*) FROM devices WHERE user_id = ?', [$uid]), 'the same browser is not a new device');
        $flagged = $this->json($adm->get('/api/admin/devices?status=flagged'))['devices'];
        $this->assertSame(1, count($flagged));
        $this->assertNotContains('identifier', json_encode($flagged), 'device identifiers are never exposed');
        $this->assertSame(200, $adm->patch('/api/admin/devices/' . $flagged[0]['id'], ['status' => 'revoked'])->status);
        $this->assertSame(401, $d3->get('/api/auth/me')->status);
        $this->assertSame('DEVICE_REVOKED', $this->json($d3->login('share@example.test'), 403)['error']['code']);
        // One session per student: d1 was closed by the later sign-ins, not by the revocation, and its device is not blocked.
        $this->assertSame('SESSION_REPLACED', $this->json($d1->get('/api/auth/me'), 401)['error']['code']);
        $this->assertSame(200, $d1->login('share@example.test')->status, 'other devices are unaffected');
        $this->assertSame('DEVICE_REVOKED', $this->json($d3->login('share@example.test'), 403)['error']['code']);
        $this->assertSame(200, $d1->get('/api/auth/me')->status, 'a refused sign-in replaces nothing');
    }

    public function testSessionsAreListedAndRevokedOnlyByTheirOwner(): void
    {
        // An administrator may have several sessions (students have one: OneDeviceTest).
        $a1 = $this->admin('a@example.test'); $a2 = $this->client('10.1.1.1'); $a2->login('a@example.test');
        $b = $this->student('b@example.test');
        $list = $this->json($a1->get('/api/auth/sessions'))['sessions'];
        $this->assertSame(2, count($list));
        $this->assertSame(1, count(array_filter($list, fn($s) => $s['current'])));
        $bSession = $this->json($b->get('/api/auth/sessions'))['sessions'][0]['id'];
        $this->assertSame(404, $a1->delete("/api/auth/sessions/$bSession")->status, "someone else's session looks like a missing one");
        $this->assertSame(200, $b->get('/api/auth/me')->status);
        $other = array_values(array_filter($list, fn($s) => !$s['current']))[0]['id'];
        $this->assertSame(204, $a1->delete("/api/auth/sessions/$other")->status);
        $this->assertSame(401, $a2->get('/api/auth/me')->status);
    }

    public function testSessionsExpireByIdleAndAbsoluteLimits(): void
    {
        $c = $this->student('exp@example.test');
        Clock::advance('+13 days');
        $this->assertSame(200, $c->get('/api/auth/me')->status, 'activity within the idle window extends the session');
        Clock::advance('+13 days'); $this->assertSame(200, $c->get('/api/auth/me')->status);
        Clock::advance('+13 days'); $this->assertSame(200, $c->get('/api/auth/me')->status);
        Clock::advance('+13 days'); $this->assertSame(200, $c->get('/api/auth/me')->status);
        Clock::advance('+13 days');
        $this->assertSame(401, $c->get('/api/auth/me')->status, 'the 60-day absolute limit ends even an active session');
        $idle = $this->student('idle@example.test');
        Clock::advance('+15 days');
        $this->assertSame(401, $idle->get('/api/auth/me')->status, 'idle for longer than 14 days');
    }

    public function testCrossOriginUnsafeRequestsAreRejected(): void
    {
        $c = $this->client();
        $body = ['email' => 'x@example.test', 'password' => self::PW, 'displayName' => 'X Tester', 'inviteCode' => 'invite-123'];
        $this->assertSame(403, $c->call('POST', '/api/auth/register', $body, ['origin' => 'https://evil.example'])->status);
        $this->assertSame(201, $c->call('POST', '/api/auth/register', $body, ['origin' => 'https://aryahub.test'])->status);
    }

    public function testAuthActionsEmitExactlyOneAnalyticsEventEach(): void
    {
        $c = $this->student('ev@example.test'); $uid = $this->userId('ev@example.test');
        $ev = fn(string $n) => $this->count('SELECT COUNT(*) FROM analytics_events WHERE user_id = ? AND event_name = ?', [$uid, $n]);
        $this->assertSame(1, $ev('signup_completed'));
        $c->post('/api/auth/logout'); $c->login('ev@example.test');
        $this->assertSame(1, $ev('login_completed')); $this->assertSame(1, $ev('logout_completed'));
        $c->login('ev@example.test', 'nope nope nope nope');
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'login_failed'"), 'failed logins are security data, not learning analytics');
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM security_events WHERE event_type = 'login_failed'"));
    }

    public function testPasswordResetIsGenericSingleUseAndRevokesSessions(): void
    {
        $c = $this->student('rst@example.test');
        $unknown = $this->client()->post('/api/auth/forgot-password', ['email' => 'ghost@example.test']);
        $this->assertSame(0, count($this->mailer->sent));
        $known = $this->client()->post('/api/auth/forgot-password', ['email' => 'rst@example.test']);
        $this->assertSame(202, $known->status);
        $this->assertSame($unknown->body, $known->body, 'must not reveal whether the account exists');
        $this->assertSame(1, count($this->mailer->sent));
        parse_str((string) parse_url($this->mailer->sent[0]['link'], PHP_URL_QUERY), $q);
        $new = 'a brand new passphrase';
        $this->assertSame(204, $this->client()->post('/api/auth/reset-password', ['token' => $q['token'], 'password' => $new])->status);
        $this->assertSame(400, $this->client()->post('/api/auth/reset-password', ['token' => $q['token'], 'password' => 'another passphrase 1'])->status, 'single use');
        $this->assertSame(401, $c->get('/api/auth/me')->status, 'old sessions revoked');
        $this->assertSame(401, $this->client()->login('rst@example.test')->status);
        $this->assertSame(200, $this->client()->login('rst@example.test', $new)->status);
        $this->assertSame('INVALID_RESET_TOKEN', $this->json($this->client()->post('/api/auth/reset-password', ['token' => str_repeat('x', 30), 'password' => $new]), 400)['error']['code']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM password_reset_tokens WHERE token_hash = ?', [$q['token']]), 'only a hash of the token is stored');
    }

    public function testExpiredResetTokensAndNewerLinksInvalidateOlderOnes(): void
    {
        $this->student('r2@example.test');
        $this->client()->post('/api/auth/forgot-password', ['email' => 'r2@example.test']);
        $this->client()->post('/api/auth/forgot-password', ['email' => 'r2@example.test']);
        $tok = fn(int $i) => (function () use ($i) { parse_str((string) parse_url($this->mailer->sent[$i]['link'], PHP_URL_QUERY), $q); return $q['token']; })();
        $this->assertSame(400, $this->client()->post('/api/auth/reset-password', ['token' => $tok(0), 'password' => 'fresh passphrase 1'])->status, 'an older link stops working');
        Clock::advance('+61 minutes');
        $this->assertSame(400, $this->client()->post('/api/auth/reset-password', ['token' => $tok(1), 'password' => 'fresh passphrase 1'])->status, 'links expire after 60 minutes');
    }

    public function testChangePasswordNeedsTheCurrentOneAndRevokesOtherSessions(): void
    {
        $a = $this->admin('cp@example.test'); $b = $this->client('10.2.2.2'); $b->login('cp@example.test');   // only an admin keeps two sessions
        $this->assertSame(403, $a->post('/api/auth/change-password', ['currentPassword' => 'wrong wrong wrong', 'newPassword' => 'a new passphrase 1'])->status);
        $this->assertSame(204, $a->post('/api/auth/change-password', ['currentPassword' => self::PW, 'newPassword' => 'a new passphrase 1'])->status);
        $this->assertSame(200, $a->get('/api/auth/me')->status);
        $this->assertSame(401, $b->get('/api/auth/me')->status);
    }

    public function testNewAccountsStartInPersianAndTehranTime(): void
    {
        $c = $this->client();
        $this->assertSame(201, $c->register('fresh@example.test', 'Fresh Student')->status);
        $this->assertSame(['language' => 'fa', 'timezone' => 'Asia/Tehran'], array_intersect_key($this->json($c->get('/api/auth/me'))['user']['preferences'], ['language' => 1, 'timezone' => 1]));
        $this->assertSame(['fa', 'Asia/Tehran'], [AryaHub\Modules\Auth\AuthService::DEFAULT_LANGUAGE, AryaHub\Modules\Auth\AuthService::DEFAULT_TIMEZONE]);
    }

    public function testProfileUpdatesValidateInput(): void
    {
        $c = $this->student('pf@example.test');
        $this->assertSame(400, $c->patch('/api/me', ['timezone' => 'Mars/Olympus'])->status);
        $this->assertSame(400, $c->patch('/api/me', [])->status);
        $ok = $this->json($c->patch('/api/me', ['timezone' => 'Asia/Tehran', 'displayName' => 'آریا عزیزی', 'language' => 'fa']));
        $this->assertSame(['language' => 'fa', 'timezone' => 'Asia/Tehran', 'showOnLeaderboard' => true], $ok['user']['preferences']);
        $this->assertSame('آریا عزیزی', $ok['user']['displayName']);
        $this->assertSame(401, $this->client()->patch('/api/me', ['displayName' => 'x'])->status);
    }

    public function testIpRateLimitingEngagesWhenEnabled(): void
    {
        $this->boot(['rate_limit_enabled' => true]);
        $c = $this->client();
        $last = 0;
        for ($i = 0; $i < 6; $i++) { $last = $c->post('/api/auth/forgot-password', ['email' => 'a@example.test'])->status; }
        $this->assertSame(429, $last);
    }

    public function testPasswordHashingBothAlgorithmsAndLongPasswords(): void
    {
        foreach (['argon2id', 'bcrypt'] as $algo) {
            $p = new Passwords(['algo' => $algo, 'memory_kib' => 8, 'time_cost' => 1, 'bcrypt_cost' => 4]);
            $long = str_repeat('é', 100);
            $h = $p->hash($long);
            $this->assertTrue($p->verify($long, $h));
            $this->assertFalse($p->verify(substr($long, 0, 80), $h), "$algo must not truncate long passwords");
            $this->assertFalse($p->verify('wrong', $h));
            $this->assertTrue($h !== $p->hash($long), 'salted');
        }
        $this->assertTrue(str_starts_with((new Passwords(['algo' => 'bcrypt', 'bcrypt_cost' => 4]))->hash('x'), 'bcrypt-sha256$'));
        $this->assertTrue((new Passwords(['algo' => 'argon2id', 'memory_kib' => 8, 'time_cost' => 1]))->needsRehash((new Passwords(['algo' => 'argon2id', 'memory_kib' => 8, 'time_cost' => 1]))->hash('x')) === false);
        $this->assertTrue((new Passwords(['algo' => 'argon2id', 'memory_kib' => 16, 'time_cost' => 1]))->needsRehash((new Passwords(['algo' => 'argon2id', 'memory_kib' => 8, 'time_cost' => 1]))->hash('x')), 'stronger settings trigger a rehash on next login');
    }

    public function testFirstAdminCanBeCreatedOnceThroughSetup(): void
    {
        $this->boot(['setup_token' => str_repeat('s', 30), 'storage_path' => sys_get_temp_dir() . '/aryahub-setup-test-' . getmypid()]);
        @mkdir(sys_get_temp_dir() . '/aryahub-setup-test-' . getmypid() . '/cache', 0777, true);
        $post = fn(array $f) => $this->app['kernel']->handle(Harness::req('POST', '/setup/admin', ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($f)));
        $good = ['token' => str_repeat('s', 30), 'email' => 'first@example.test', 'displayName' => 'First', 'password' => 'a long first passphrase'];
        $this->assertSame(403, $post(['token' => 'wrong'] + $good)->status);
        $this->assertSame(422, $post(['password' => 'short'] + $good)->status);
        $this->assertSame(200, $post($good)->status);
        $this->assertSame('admin', $this->db->value("SELECT role FROM users WHERE email = 'first@example.test'"));
        $this->assertSame(409, $post(['email' => 'second@example.test'] + $good)->status, 'only while no administrator exists');
        $this->assertSame(200, $this->client()->login('first@example.test', 'a long first passphrase')->status);
    }

    public function testResetLinkKeepsTheInstallFolderAndTheConfiguredHost(): void
    {
        $this->student('base@example.test');
        $send = function (string $base): string {
            $before = count($this->mailer->sent);
            $req = new Request('POST', '/api/auth/forgot-password', [],
                ['content-type' => 'application/json', 'origin' => Env::config()->appUrl(), 'host' => 'evil.example', 'user-agent' => 'Mozilla/5.0'],
                [], (string) json_encode(['email' => 'base@example.test']), '203.0.113.20', $base);
            $this->assertSame(202, $this->app['kernel']->handle($req)->status, 'same-origin POST is accepted under the base');
            $this->assertSame($before + 1, count($this->mailer->sent));
            return $this->mailer->sent[$before]['link'];
        };
        $sub = $send('/learning');
        $this->assertTrue(str_starts_with($sub, Env::config()->appUrl() . '/learning/reset-password?token='), "link under /learning: $sub");
        $this->assertNotContains('evil.example', $sub, 'the host comes from config, never from the request');
        $top = $send('');
        $this->assertTrue(str_starts_with($top, Env::config()->appUrl() . '/reset-password?token='), "link at the root: $top");
        $this->app['auth']->requestPasswordReset('base@example.test', '/x"><script>');
        $this->assertTrue(str_starts_with(end($this->mailer->sent)['link'], Env::config()->appUrl() . '/reset-password?token='), 'an invalid base is dropped');
    }
}
