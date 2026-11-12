<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Clock;

/**
 * Rate limits with limiting ENABLED. Signed-in callers are budgeted per user+IP, anonymous callers per IP, so a class sharing one
 * NAT address is not throttled as a single client. The clock is frozen early in a window so a minute boundary cannot flake a test.
 */
final class RateLimitTest extends ApiTestCase
{
    private const NAT = '203.0.113.99';

    private function limited(array $over = []): void
    {
        $this->boot($over + ['rate_limit_enabled' => true]);
        Clock::freeze(new DateTimeImmutable('2026-05-01 10:00:05', new DateTimeZone('UTC')));
    }

    /** A student behind the shared NAT address, created without touching the limiter's budget semantics. */
    private function natStudent(int $n): Client
    {
        $email = "nat$n@example.test";
        $this->app['auth']->provisionUser($email, self::PW, "Nat $n", 'student');
        $c = $this->client(self::NAT, "Mozilla/5.0 (X11; Linux x86_64) Chrome/120.$n Safari/537.36");
        $this->assertSame(200, $c->login($email)->status, "login $n");
        return $c;
    }

    private function assignment(Client $adm): string
    {
        return $this->json($adm->post('/api/admin/assignments', ['title' => 'Rate', 'status' => 'published']), 201)['assignment']['id'];
    }

    public function testAClassBehindOneNatAddressIsNotThrottledAsOneClient(): void
    {
        $this->limited();
        $adm = $this->admin(); $id = $this->assignment($adm);
        $students = array_map(fn(int $n) => $this->natStudent($n), range(1, 15));
        $sent = 0;
        foreach ($students as $s) {
            for ($i = 0; $i < 25; $i++) { $this->assertSame(200, $s->put("/api/assignments/$id/state", ['status' => $i % 2 ? 'in_progress' : 'completed'])->status, 'request ' . ++$sent); }
        }
        $this->assertSame(375, $sent, 'far above the old 120-per-IP ceiling');
    }

    public function testOneUserIsStillLimitedAndOthersOnTheSameIpAreNot(): void
    {
        $this->limited();
        $adm = $this->admin(); $id = $this->assignment($adm);
        $a = $this->natStudent(1); $b = $this->natStudent(2);
        for ($i = 0; $i < 120; $i++) { $this->assertSame(200, $a->put("/api/assignments/$id/state", ['status' => 'completed'])->status); }
        $r = $a->put("/api/assignments/$id/state", ['status' => 'completed']);
        $this->assertSame(429, $r->status);
        $this->assertTrue((int) ($r->headers['Retry-After'] ?? 0) >= 1, 'Retry-After tells the client when to retry');
        $this->assertSame(200, $b->put("/api/assignments/$id/state", ['status' => 'completed'])->status, 'a classmate on the same IP is unaffected');
        Clock::advance('+1 minute');
        $this->assertSame(200, $a->put("/api/assignments/$id/state", ['status' => 'completed'])->status, 'the window rolls over');
    }

    public function testAnonymousFloodsAreLimitedPerIp(): void
    {
        $this->limited();
        $a = $this->client('198.51.100.1'); $b = $this->client('198.51.100.2');
        for ($i = 0; $i < 120; $i++) { $this->assertSame(204, $a->post('/api/auth/logout')->status, "anonymous request $i"); }
        $this->assertSame(429, $a->post('/api/auth/logout')->status);
        $this->assertSame(204, $b->post('/api/auth/logout')->status, 'another address has its own budget');
    }

    public function testTheIpWideCeilingStillBacksUpTheUserBuckets(): void
    {
        $this->limited(['rate_limit_ip_unsafe_per_min' => 40]);
        $adm = $this->admin(); $id = $this->assignment($adm);
        $a = $this->natStudent(1); $b = $this->natStudent(2);
        $ok = 0;
        for ($i = 0; $i < 20; $i++) { foreach ([$a, $b] as $c) { $ok += $c->put("/api/assignments/$id/state", ['status' => 'completed'])->status === 200 ? 1 : 0; } }
        // 2 logins + 40-cap: the two logins already used 2 of the IP budget
        $this->assertSame(38, $ok, 'the shared-IP ceiling cuts in once ALL users on that address pass it');
        $this->assertSame(429, $a->put("/api/assignments/$id/state", ['status' => 'completed'])->status);
    }

    public function testAutosaveHasItsOwnGenerousBucketThatIsStillBounded(): void
    {
        $this->limited();
        $adm = $this->admin(); $id = $this->assignment($adm); $quiz = $this->publishQuiz($adm);
        $stu = $this->natStudent(1);
        $att = $this->json($stu->post("/api/quizzes/$quiz/attempts"), 201)['attempt'];
        $q = $att['questions'][0]; $path = "/api/attempts/{$att['attemptId']}/answers/{$q['id']}";
        $body = ['answer' => ['optionIds' => [$q['options'][0]['id']]]];
        for ($i = 0; $i < 150; $i++) { $this->assertSame(200, $stu->put($path, $body)->status, "autosave $i"); }
        for ($i = 0; $i < 5; $i++) { $this->assertSame(200, $stu->put("/api/assignments/$id/state", ['status' => 'in_progress'])->status, 'autosave did not eat the general budget'); }
        for ($i = 150; $i < 300; $i++) { $this->assertSame(200, $stu->put($path, $body)->status); }
        $r = $stu->put($path, $body);
        $this->assertSame(429, $r->status, 'but autosave is not unlimited: the 301st in a minute is refused');
        $this->assertTrue((int) ($r->headers['Retry-After'] ?? 0) >= 1);
    }

    public function testResourceSearchIsRateLimited(): void
    {
        $this->limited();
        $a = $this->natStudent(1); $b = $this->natStudent(2);
        for ($i = 0; $i < 60; $i++) { $this->assertSame(200, $a->get('/api/resources?q=x')->status, "search $i"); }
        $this->assertSame(429, $a->get('/api/resources?q=x')->status);
        $this->assertSame(200, $b->get('/api/resources?q=x')->status, 'per user, not per address');
        $this->assertSame(401, $this->client('198.51.100.7')->get('/api/resources?q=x')->status, 'anonymous callers are still refused by authentication');
    }

    public function testRateLimitBucketsHoldNeitherIpNorUserId(): void
    {
        $this->limited();
        $s = $this->natStudent(1);
        $s->put('/api/assignments/00000000-0000-4000-8000-000000000000/state', ['status' => 'completed']);
        $uid = $this->userId('nat1@example.test');
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM rate_limits WHERE bucket LIKE ? OR bucket LIKE ?", ['%' . self::NAT . '%', "%$uid%"]));
        $this->assertSame(64, strlen((string) $this->db->value('SELECT bucket FROM rate_limits LIMIT 1')), 'only HMAC digests are stored');
    }
}
