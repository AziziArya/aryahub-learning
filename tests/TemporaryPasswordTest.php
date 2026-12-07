<?php
declare(strict_types=1);

use AryaHub\Core\Clock;
use AryaHub\Modules\Auth\TemporaryPasswords;

final class TemporaryPasswordTest extends ApiTestCase
{
    private const NEW_PW = 'a brand new passphrase';

    /** @return array{0: Client, 1: Client, 2: string} admin, student (signed in), student id */
    private function people(): array
    {
        $adm = $this->admin();
        $s = $this->student('kid@example.test', 'Kid Person');
        return [$adm, $s, $this->userId('kid@example.test')];
    }

    private function temp(Client $adm, string $id, array $body = []): array { return $this->json($adm->post("/api/admin/users/$id/temporary-password", $body), 201); }

    public function testOnlyTheAdminCanSetOneAndNeverForThemself(): void
    {
        [$adm, $s, $id] = $this->people();
        $this->assertSame(403, $s->post("/api/admin/users/$id/temporary-password")->status);
        $this->assertSame(401, $this->client()->post("/api/admin/users/$id/temporary-password")->status);
        $this->assertSame(403, $adm->post('/api/admin/users/' . $this->userId('admin@example.test') . '/temporary-password')->status);
        $this->assertSame(400, $adm->post("/api/admin/users/$id/temporary-password", ['password' => 'short one'])->status);
        $this->assertSame(400, $adm->post("/api/admin/users/$id/temporary-password", ['password' => 'kid@example.test'])->status);
        $this->assertSame(404, $adm->post('/api/admin/users/01900000-0000-7000-8000-000000000000/temporary-password')->status);
        $this->assertSame(200, $s->get('/api/dashboard')->status, 'refused requests change nothing');
    }

    public function testItClosesSessionsReplacesThePasswordAndForcesAChange(): void
    {
        [$adm, $s, $id] = $this->people();
        $set = $this->temp($adm, $id);
        $pw = $set['password'];
        $this->assertTrue(strlen($pw) >= 12 && strspn($pw, TemporaryPasswords::ALPHABET) === strlen($pw), 'generated from the unambiguous alphabet');
        $this->assertSame(0, preg_match('/[0O1lIio]/', $pw));
        $this->assertSame(401, $s->get('/api/dashboard')->status, 'the open session is closed');
        $this->assertSame(401, $this->client()->login('kid@example.test')->status, 'the old password is gone');

        $c = $this->client();
        $this->assertSame(true, $this->json($c->login('kid@example.test', $pw))['user']['mustChangePassword']);
        $this->assertSame(true, $this->json($c->get('/api/auth/me'))['user']['mustChangePassword']);
        foreach (['/api/dashboard', '/api/quizzes', '/api/workspace/tasks'] as $path) {
            $r = $c->get($path);
            $this->assertSame([403, 'PASSWORD_CHANGE_REQUIRED'], [$r->status, $r->decoded()['error']['code']], $path);
        }
        $this->assertSame(403, $c->patch('/api/me', ['displayName' => 'Other Name'])->status);

        $same = $c->post('/api/auth/change-password', ['currentPassword' => $pw, 'newPassword' => $pw]);
        $this->assertSame([400, 'SAME_AS_TEMPORARY'], [$same->status, $same->decoded()['error']['code']]);
        $this->assertSame(400, $c->post('/api/auth/change-password', ['currentPassword' => $pw, 'newPassword' => 'password123'])->status);
        $this->assertSame(204, $c->post('/api/auth/change-password', ['currentPassword' => $pw, 'newPassword' => self::NEW_PW])->status);
        $this->assertSame(200, $c->get('/api/dashboard')->status);
        $this->assertSame(false, $this->json($c->get('/api/auth/me'))['user']['mustChangePassword']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM temporary_passwords'));
    }

    public function testItExpiresAfter72Hours(): void
    {
        [$adm, , $id] = $this->people();
        Clock::freeze(new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')));
        $pw = $this->temp($adm, $id)['password'];
        $c = $this->client();
        $this->assertSame(200, $c->login('kid@example.test', $pw)->status);
        Clock::advance('+72 hours');
        $this->assertSame(401, $c->get('/api/auth/me')->status, 'the session opened with it dies too');
        $late = $this->client()->login('kid@example.test', $pw);
        $this->assertSame([403, 'TEMP_PASSWORD_EXPIRED'], [$late->status, $late->decoded()['error']['code']]);
        $this->assertSame(401, $this->client()->login('kid@example.test', 'not it at all')->status, 'a wrong password learns nothing');
    }

    public function testThePasswordAppearsOnlyInTheOneAnswer(): void
    {
        [$adm, , $id] = $this->people();
        $chosen = 'orange-teapot-93-river';
        $this->assertSame($chosen, $this->temp($adm, $id, ['password' => $chosen])['password']);
        foreach (["/api/admin/users/$id", '/api/admin/users?page=1&pageSize=25', '/api/admin/audit?page=1&pageSize=50'] as $path) { $this->assertNotContains($chosen, $adm->get($path)->body, $path); }
        foreach (['audit_log', 'security_events', 'analytics_events', 'users', 'temporary_passwords'] as $table) {
            $this->assertNotContains($chosen, (string) json_encode($this->db->all("SELECT * FROM $table")), $table);
        }
        foreach (glob(sys_get_temp_dir() . '/aryahub-test-logs/*.log') ?: [] as $log) { $this->assertNotContains($chosen, (string) file_get_contents($log)); }
        $row = $this->db->one("SELECT entity_id FROM audit_log WHERE action = 'user.temporary_password_set'");
        $this->assertSame($id, $row['entity_id']);
        $detail = $this->json($adm->get("/api/admin/users/$id"))['user']['temporaryAccess'];
        $this->assertSame([true, true, false], [$detail['available'], $detail['active'], $detail['expired']]);
    }

    public function testItIsRateLimitedPerHour(): void
    {
        [, , $id] = $this->people();
        $this->boot(['rate_limit_enabled' => true]);
        $adm = $this->client('192.0.2.200');
        $this->assertSame(200, $adm->login('admin@example.test')->status);
        $last = 0;
        for ($i = 0; $i < 21; $i++) { $last = $adm->post("/api/admin/users/$id/temporary-password")->status; }
        $this->assertSame(429, $last);
    }

    public function testBeforeTheMigrationEverythingElseStillWorks(): void
    {
        [$adm, $s, $id] = $this->people();
        $row = $this->db->one('SELECT * FROM schema_migrations WHERE name = ?', [TemporaryPasswords::MIGRATION]);
        $this->db->exec('DELETE FROM schema_migrations WHERE name = ?', [TemporaryPasswords::MIGRATION]);
        try {
            $this->boot();
            $adm = $this->client();
            $this->assertSame(200, $adm->login('admin@example.test')->status);
            $r = $adm->post("/api/admin/users/$id/temporary-password");
            $this->assertSame([409, 'MIGRATION_PENDING'], [$r->status, $r->decoded()['error']['code']]);
            $this->assertSame(false, $this->json($adm->get("/api/admin/users/$id"))['user']['temporaryAccess']['available']);
            $c = $this->client();
            $this->assertSame(200, $c->login('kid@example.test')->status);
            $this->assertSame(200, $c->get('/api/dashboard')->status);
        } finally {
            $this->db->exec('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?,?,?)', [$row['name'], $row['checksum'], $row['applied_at']]);
        }
    }

    public function testEmailResetIsOffUnlessTheConfigTurnsItOn(): void
    {
        $this->student('mail@example.test');
        $this->boot(['password_reset_email' => false]);
        $r = $this->client()->post('/api/auth/forgot-password', ['email' => 'mail@example.test']);
        $this->assertSame(202, $r->status);
        $this->assertSame([], $this->mailer->sent);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM password_reset_tokens'));
        $this->assertFalse(Env::config()->passwordResetEmail(), 'off when the key is absent');
    }
}
