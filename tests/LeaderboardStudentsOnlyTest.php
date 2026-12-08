<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** The administrator is never ranked and never counts towards anybody's rank or score; stored points stay. */
final class LeaderboardStudentsOnlyTest extends ApiTestCase
{
    private function live(Client $adm, Client $creator): string
    {
        $id = $this->json($creator->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($creator->post("/api/my/quizzes/$id/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$id/approve", []));
        return $id;
    }

    private function points(string $email, int $amount): void
    {
        $this->db->exec("INSERT INTO xp_events (id, user_id, amount, source_type, reason, idempotency_key, created_at) VALUES (UUID(), ?, ?, 'focus', 'focus_completed', UUID(), UTC_TIMESTAMP(3))", [$this->userId($email), $amount]);
    }

    public function testTheAdministratorIsInNoRankingAndShiftsNoRank(): void
    {
        $adm = $this->admin();
        $first = $this->student('first@example.test', 'Sara Ahmadi');
        $second = $this->student('second@example.test', 'Babak Karimi');
        $official = $this->publishQuiz($adm);
        $this->json($adm->post('/api/admin/weekly-challenges', ['quizId' => $official, 'startAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'endAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]), 201);
        $byAdmin = $this->live($adm, $adm);
        $byStudent = $this->live($adm, $first);
        $group = $this->json($adm->post('/api/study-groups', ['name' => 'Class']), 201);
        foreach ([$first, $second] as $s) { $this->json($s->post('/api/study-groups/join', ['code' => $group['code']])); }
        $this->assertSame(204, $adm->post("/api/study-groups/{$group['id']}/quizzes", ['quizId' => $official])->status);
        // attempts the administrator made before the account became read-only: they are still stored and must not count
        $this->db->exec("UPDATE users SET role = 'student' WHERE email = 'admin@example.test'");
        foreach ([$official, $byStudent] as $quiz) { $this->takeQuiz($adm, $quiz); }
        $this->db->exec("UPDATE users SET role = 'admin' WHERE email = 'admin@example.test'");
        foreach ([$first, $second] as $c) { $this->takeQuiz($c, $official); }
        foreach ([$first, $second] as $c) { $this->takeQuiz($c, $byAdmin); }
        $this->takeQuiz($second, $byStudent);
        $this->points('admin@example.test', 5000);
        $this->points('first@example.test', 300);
        $this->points('second@example.test', 100);
        $stored = $this->xpOf('admin@example.test');

        foreach (['week', 'all'] as $period) {
            $board = $this->json($first->get("/api/leaderboard?period=$period"))['leaderboard'];
            $this->assertSame([[1, true], [2, false]], array_map(static fn(array $e): array => [$e['rank'], $e['isMe']], $board['entries']), $period);
            $this->assertSame(2, $this->json($second->get("/api/leaderboard?period=$period"))['leaderboard']['me']['rank'], $period);
            $own = $this->json($adm->get("/api/leaderboard?period=$period"))['leaderboard'];
            $this->assertSame([2, null], [count($own['entries']), $own['me']['rank']], 'the administrator has no rank either');
        }

        $makers = $this->json($second->get('/api/leaderboard/creators'))['leaderboard']['entries'];
        $this->assertSame([[$this->userId('first@example.test'), 1, 1]], array_map(static fn(array $e): array => [$e['creatorId'], $e['rank'], $e['creatorScore']], $makers), "the administrator's attempt does not count");
        $this->assertSame(1, $this->json($second->get('/api/creators/' . $this->userId('first@example.test')))['creator']['creatorScore']);

        $weekly = $this->json($first->get('/api/weekly-challenge'))['challenge'];
        $this->assertSame([2, 2], [$weekly['participants'], count($weekly['top'])]);

        $detail = $this->json($first->get("/api/study-groups/{$group['id']}"))['group'];
        $this->assertSame(2, count($detail['quizzes'][0]['results']), 'group quiz results rank students');
        $this->assertSame([3, null], [count($detail['members']), $detail['members'][2]['xp']], 'listed as a member, last and without points');
        $this->assertTrue($detail['members'][0]['xp'] > $detail['members'][1]['xp']);

        $this->assertSame($stored, $this->xpOf('admin@example.test'), 'nothing was deleted');
    }
}
