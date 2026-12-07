<?php
declare(strict_types=1);

use AryaHub\Core\Clock;

/** Invite-code groups, weekly challenge and search: membership, ownership, limits, privacy. */
final class StudyGroupTest extends ApiTestCase
{
    private function group(Client $c, string $name = 'Math'): array { return $this->json($c->post('/api/study-groups', ['name' => $name]), 201); }
    private function show(Client $c, string $id): array { return $this->json($c->get("/api/study-groups/$id"))['group']; }

    public function testOnlyMembersSeeAGroupAndTheCreatorManagesIt(): void
    {
        $owner = $this->student('o@example.test', 'Sara Ahmadi'); $b = $this->student('b@example.test', 'Babak Karimi'); $c = $this->student();
        $g = $this->group($owner);
        $this->assertSame(404, $b->get("/api/study-groups/{$g['id']}")->status);
        $this->assertSame(404, $b->post('/api/study-groups/join', ['code' => 'ZZZZZZZZ'])->status);
        $this->json($b->post('/api/study-groups/join', ['code' => strtolower(substr($g['code'], 0, 4)) . '-' . substr($g['code'], 4)]));
        $seen = $this->show($b, $g['id']);
        $this->assertSame([2, false], [$seen['memberCount'], $seen['isOwner']]);
        $this->assertFalse(str_contains(json_encode($seen), 'Ahmadi'), 'others see the short name');
        $this->assertFalse(isset($seen['members'][0]['userId']));
        $this->assertSame(403, $b->delete("/api/study-groups/{$g['id']}")->status);
        $this->assertSame(409, $owner->post("/api/study-groups/{$g['id']}/leave")->status);
        $member = array_values(array_filter($this->show($owner, $g['id'])['members'], static fn(array $m): bool => !$m['isMe']))[0];
        $this->assertSame(404, $c->delete("/api/study-groups/{$g['id']}/members/{$member['userId']}")->status);
        $this->assertSame(204, $owner->delete("/api/study-groups/{$g['id']}/members/{$member['userId']}")->status);
        $this->assertSame(404, $b->get("/api/study-groups/{$g['id']}")->status);
        $this->assertSame(404, $b->post('/api/study-groups/join', ['code' => $g['code']])->status, 'a removed member does not return');
        $this->assertSame(204, $owner->delete("/api/study-groups/{$g['id']}")->status);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM study_group_members'));
    }

    public function testSizeAndCountLimitsAndLeaving(): void
    {
        $owner = $this->student(); $g = $this->group($owner);
        $s = $this->student();
        $this->json($s->post('/api/study-groups/join', ['code' => $g['code']]));
        $this->assertSame(204, $s->post("/api/study-groups/{$g['id']}/leave")->status);
        $this->json($s->post('/api/study-groups/join', ['code' => $g['code']]));
        for ($i = 0; $i < 28; $i++) {
            $u = $this->student();
            $this->db->exec('INSERT INTO study_group_members (group_id, user_id, joined_at) SELECT ?, id, UTC_TIMESTAMP(3) FROM users WHERE id NOT IN (SELECT user_id FROM study_group_members) LIMIT 1', [$g['id']]);
        }
        $late = $this->student();
        $this->assertSame(409, $late->post('/api/study-groups/join', ['code' => $g['code']])->status, 'thirty is the limit');
        for ($i = 0; $i < 4; $i++) { $this->group($owner, "G$i"); }
        $this->assertSame(409, $owner->post('/api/study-groups', ['name' => 'Sixth'])->status);
        $this->assertSame(400, $late->post('/api/study-groups', ['name' => 'x'])->status);
    }

    public function testGroupQuizzesMustAlreadyBeOpenAndRankingHidesWhoAsked(): void
    {
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $owner = $this->student(); $b = $this->student();
        $g = $this->group($owner);
        $this->json($b->post('/api/study-groups/join', ['code' => $g['code']]));
        $private = $this->json($b->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->assertSame(404, $b->post("/api/study-groups/{$g['id']}/quizzes", ['quizId' => $private])->status, 'unreviewed quizzes stay out');
        $this->assertSame(204, $owner->post("/api/study-groups/{$g['id']}/quizzes", ['quizId' => $quiz])->status);
        $this->assertSame(403, $b->delete("/api/study-groups/{$g['id']}/quizzes/$quiz")->status);
        $this->takeQuiz($b, $quiz);
        $this->assertSame(1, count($this->show($owner, $g['id'])['quizzes'][0]['results']));
        $this->json($b->patch('/api/me', ['showOnLeaderboard' => false]));
        $this->assertSame([], $this->show($owner, $g['id'])['quizzes'][0]['results']);
        $this->assertSame(1, count($this->show($b, $g['id'])['quizzes'][0]['results']), 'still visible to themselves');
    }

    public function testTheWeeklyChallengeCountsTheFirstAttemptInItsWindow(): void
    {
        Clock::freeze(new DateTimeImmutable('2026-05-02 08:00:00', new DateTimeZone('UTC')));
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm); $s = $this->student();
        $this->assertSame(null, $this->json($s->get('/api/weekly-challenge'))['challenge']);
        $body = ['quizId' => $quiz, 'startAt' => '2026-05-01T00:00:00Z', 'endAt' => '2026-05-08T00:00:00Z'];
        $this->assertSame(403, $s->post('/api/admin/weekly-challenges', $body)->status);
        $this->assertSame(400, $adm->post('/api/admin/weekly-challenges', ['endAt' => '2026-04-01T00:00:00Z'] + $body)->status);
        $this->json($adm->post('/api/admin/weekly-challenges', $body), 201);
        $this->takeQuiz($s, $quiz, false);
        $this->takeQuiz($s, $quiz, true);
        $c = $this->json($s->get('/api/weekly-challenge'))['challenge'];
        $this->assertSame([1, 0.0, false], [$c['participants'], $c['mine']['percentage'], $c['ended']]);
        Clock::freeze(new DateTimeImmutable('2026-05-09 08:00:00', new DateTimeZone('UTC')));
        $this->assertTrue($this->json($s->get('/api/weekly-challenge'))['challenge']['ended']);
    }

    public function testSearchReturnsOnlyWhatTheCallerMayOpen(): void
    {
        $a = $this->student(); $b = $this->student();
        $this->json($a->post('/api/workspace/notes', ['title' => 'Photosynthesis note']), 201);
        $this->json($a->post('/api/workspace/tasks', ['title' => 'Photosynthesis task']), 201);
        $mine = $this->json($a->get('/api/search?q=Photosyn'));
        $this->assertSame([1, 1], [count($mine['notes']), count($mine['tasks'])]);
        $other = $this->json($b->get('/api/search?q=Photosyn'));
        $this->assertSame([[], []], [$other['notes'], $other['tasks']]);
        $this->assertSame([], $this->json($a->get('/api/search?q=' . rawurlencode('%%')))['notes'], 'not a pattern');
        $this->assertSame(400, $a->get('/api/search?q=a')->status);
        $this->assertSame(401, $this->client()->get('/api/search?q=abc')->status);
    }

    public function testOnlyTheAdminDeletesAnyGroup(): void
    {
        $adm = $this->admin(); $s = $this->student(); $g = $this->group($s);
        $this->assertSame(403, $s->get('/api/admin/study-groups')->status);
        $this->assertSame(204, $adm->delete("/api/admin/study-groups/{$g['id']}")->status);
    }

    public function testBeforeTheMigrationGroupsAreOff(): void
    {
        $s = $this->student();
        $this->db->exec("DELETE FROM schema_migrations WHERE name = '016_study_groups.sql'");
        try {
            $this->assertSame(['available' => false, 'groups' => []], $this->json($s->get('/api/study-groups')));
            $this->assertSame(409, $s->post('/api/study-groups', ['name' => 'No'])->status);
            $this->assertSame(null, $this->json($s->get('/api/weekly-challenge'))['challenge']);
            $this->json($s->get('/api/search?q=abc'));
        } finally {
            $this->db->exec("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('016_study_groups.sql', ?, UTC_TIMESTAMP(3))", [hash_file('sha256', dirname(__DIR__) . '/database/migrations/016_study_groups.sql')]);
        }
    }
}
