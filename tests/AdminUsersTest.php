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
        $this->assertSame(['allowed' => true, 'blockers' => []], $u['deletion']);
        foreach (['password', 'analytics', 'token', 'hash'] as $secret) { $this->assertNotContains($secret, strtolower(json_encode($u, JSON_THROW_ON_ERROR)), "no $secret in the detail"); }

        $me = $this->json($adm->get('/api/admin/users/' . $this->userId('admin@example.test')))['user'];
        $this->assertSame(['allowed' => false, 'blockers' => ['self', 'not_student']], $me['deletion'], 'an admin looking at themselves');
    }

    public function testTheDetailIsAdminOnlyAndUnknownIdsAre404(): void
    {
        $adm = $this->admin(); $s = $this->student('ada@example.test', 'Ada Lovelace'); $id = $this->userId('ada@example.test');
        $this->assertSame(401, $this->client()->get("/api/admin/users/$id")->status);
        $this->assertSame(403, $s->get("/api/admin/users/$id")->status);
        $this->assertSame(404, $adm->get('/api/admin/users/00000000-0000-4000-8000-000000000000')->status);
        $this->assertSame(400, $adm->get('/api/admin/users/not-a-uuid')->status);
    }
}
