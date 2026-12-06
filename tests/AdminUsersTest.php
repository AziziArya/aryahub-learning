<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** Admin user management: the list (search, role and status filters), the detail of one account. */
final class AdminUsersTest extends ApiTestCase
{
    /** @return list<string> e-mails of the listed users, newest first */
    private function emails(Client $adm, string $query): array
    {
        return array_column($this->json($adm->get('/api/admin/users' . $query))['users'], 'email');
    }

    public function testTheListFiltersByRoleStatusAndSearch(): void
    {
        $adm = $this->admin();
        $this->student('ada@example.test', 'Ada Lovelace'); $this->student('ben@example.test', 'Ben Taylor'); $this->student('cy@example.test', 'Cy Young');
        $this->assertSame(200, $adm->patch('/api/admin/users/' . $this->userId('ben@example.test'), ['accountStatus' => 'suspended'])->status);

        $all = $this->json($adm->get('/api/admin/users'));
        $this->assertSame([4, 1, 25], [$all['total'], $all['page'], $all['pageSize']]);
        $this->assertSame(['admin@example.test'], $this->emails($adm, '?role=admin'));
        $this->assertSame(3, count($this->emails($adm, '?role=student')));
        $this->assertSame(['ben@example.test'], $this->emails($adm, '?accountStatus=suspended'));
        $this->assertSame(['cy@example.test', 'ada@example.test'], $this->emails($adm, '?role=student&accountStatus=active'));
        $this->assertSame(['ada@example.test'], $this->emails($adm, '?q=lovelace'), 'search by name');
        $this->assertSame(['ben@example.test'], $this->emails($adm, '?q=ben@exam'), 'search by e-mail');
        $this->assertSame([], $this->emails($adm, '?q=ben&accountStatus=active'), 'search and filters combine');
        $p2 = $this->json($adm->get('/api/admin/users?pageSize=2&page=2'));
        $this->assertSame([4, 2, 2, 2], [$p2['total'], $p2['page'], $p2['pageSize'], count($p2['users'])]);
        $this->assertSame(400, $adm->get('/api/admin/users?role=root')->status);
        $this->assertSame(400, $adm->get('/api/admin/users?accountStatus=gone')->status);
        $row = $this->json($adm->get('/api/admin/users?role=admin'))['users'][0];
        $this->assertSame(['id', 'email', 'displayName', 'role', 'accountStatus', 'createdAt', 'lastLoginAt', 'deviceCount', 'flaggedDeviceCount'], array_keys($row), 'the list keeps its shape');
    }

    public function testTheDetailShowsTheProfileAndTheActivity(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $s = $this->student('ada@example.test', 'Ada Lovelace'); $id = $this->userId('ada@example.test');
        $this->takeQuiz($s, $quiz, true);
        $s->post('/api/workspace/tasks', ['title' => 'Read chapter 3']);

        $u = $this->json($adm->get("/api/admin/users/$id"))['user'];
        $this->assertSame([$id, 'ada@example.test', 'Ada Lovelace', 'student', 'active'], [$u['id'], $u['email'], $u['displayName'], $u['role'], $u['accountStatus']]);
        $this->assertSame(['2026-05-01T10:00:00.000Z', '2026-05-01T10:00:00.000Z'], [$u['createdAt'], $u['lastLoginAt']]);
        $a = $u['activity'];
        $this->assertSame([1, 1, 0, 0], [$a['quizAttempts'], $a['submittedAttempts'], $a['createdQuizzes'], $a['publishedQuizzes']]);
        $this->assertTrue($a['xp'] > 0 && $a['devices'] === 1, 'xp and devices are counted');
        $this->assertSame(['allowed' => true, 'blockers' => [], 'quizzesDeleted' => 0, 'quizzesArchived' => 0], $u['deletion']);
        foreach (['password', 'analytics', 'token', 'hash'] as $secret) { $this->assertNotContains($secret, strtolower(json_encode($u, JSON_THROW_ON_ERROR)), "no $secret in the detail"); }

        $me = $this->json($adm->get('/api/admin/users/' . $this->userId('admin@example.test')))['user'];
        $this->assertSame(['allowed' => false, 'blockers' => ['self', 'not_student'], 'quizzesDeleted' => 0, 'quizzesArchived' => 0], $me['deletion'], 'an admin looking at themselves: no preview, although they own a published quiz');
    }

    public function testTheDetailIsAdminOnlyAndUnknownIdsAre404(): void
    {
        $adm = $this->admin(); $s = $this->student('ada@example.test', 'Ada Lovelace'); $id = $this->userId('ada@example.test');
        $this->assertSame(401, $this->client()->get("/api/admin/users/$id")->status);
        $this->assertSame(403, $s->get("/api/admin/users/$id")->status);
        $this->assertSame(404, $adm->get('/api/admin/users/00000000-0000-4000-8000-000000000000')->status);
        $this->assertSame(400, $adm->get('/api/admin/users/not-a-uuid')->status);
    }

    public function testAnAdminCanRenameAnAccountWithTheTwoWordRule(): void
    {
        $adm = $this->admin(); $old = $this->student('old@example.test', 'Ada'); $id = $this->userId('old@example.test');
        $other = $this->student('other@example.test', 'Bob');
        $name = fn(): string => (string) $this->db->value('SELECT display_name FROM users WHERE id = ?', [$id]);

        $r = $adm->patch("/api/admin/users/$id", ['displayName' => 'Grace']);
        $this->assertSame([400, 'FULL_NAME_REQUIRED'], [$r->status, $r->decoded()['error']['code']], 'one word is refused');
        $this->assertSame(400, $adm->patch("/api/admin/users/$id", ['displayName' => '  '])->status);
        $this->assertSame('Ada', $name());
        $this->assertSame(200, $adm->patch("/api/admin/users/$id", ['displayName' => ' Ada '])->status, 'the current name sent back is not a change');
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM audit_log WHERE action = 'user.name_changed'"), 'and is not audited');

        $r = $adm->patch("/api/admin/users/$id", ['displayName' => "  آریا \t عزیزی "]);
        $this->assertSame([200, 'آریا عزیزی'], [$r->status, $this->json($r)['user']['displayName']]);
        $this->assertSame('آریا عزیزی', $name());
        $this->assertSame('آریا عزیزی', $this->json($old->get('/api/auth/me'))['user']['displayName'], 'the student sees the new name on the next request');
        $this->assertSame(200, $adm->patch("/api/admin/users/$id", ['displayName' => 'Ada Lovelace', 'accountStatus' => 'suspended'])->status, 'name and status together');
        $this->assertSame(['Ada Lovelace', 'suspended'], [$name(), $this->db->value('SELECT account_status FROM users WHERE id = ?', [$id])]);

        $audit = $this->db->all("SELECT actor_user_id, entity_id, metadata FROM audit_log WHERE action = 'user.name_changed' ORDER BY created_at, id");
        $this->assertSame([$this->userId('admin@example.test'), $this->userId('admin@example.test')], array_column($audit, 'actor_user_id'));
        $this->assertSame([$id, $id], array_column($audit, 'entity_id'));
        $dump = json_encode($this->db->all('SELECT * FROM audit_log'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['Lovelace', 'عزیزی', 'Grace'] as $personal) { $this->assertNotContains($personal, $dump, 'no name in the audit log'); }

        $this->assertSame(403, $adm->patch('/api/admin/users/' . $this->userId('admin@example.test'), ['displayName' => 'Ad Min'])->status, 'an admin edits their own name through /api/me');
        $this->assertSame(403, $other->patch("/api/admin/users/$id", ['displayName' => 'Some One'])->status, 'students cannot');
    }
}
