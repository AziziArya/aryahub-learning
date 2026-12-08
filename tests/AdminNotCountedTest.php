<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** Counters hold students: studying together, community quiz numbers and stars, group sizes. */
final class AdminNotCountedTest extends ApiTestCase
{
    private function asStudentBriefly(callable $do): void
    {
        $this->db->exec("UPDATE users SET role = 'student' WHERE email = 'admin@example.test'");
        $do();
        $this->db->exec("UPDATE users SET role = 'admin' WHERE email = 'admin@example.test'");
    }

    public function testCommunityNumbersAndStarsCountStudentsOnly(): void
    {
        $adm = $this->admin(); $maker = $this->student('m@example.test'); $s = $this->student('s@example.test');
        $quiz = $this->json($maker->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($maker->post("/api/my/quizzes/$quiz/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$quiz/approve", []));
        $this->asStudentBriefly(function () use ($adm, $quiz): void { $this->takeQuiz($adm, $quiz, false); $this->json($adm->post("/api/quizzes/$quiz/rating", ['rating' => 1])); });
        $this->takeQuiz($s, $quiz, true);
        $rated = $this->json($s->post("/api/quizzes/$quiz/rating", ['rating' => 5]));
        $this->assertSame([1, 5.0], [$rated['count'], $rated['average']]);

        $metrics = $this->json($maker->get('/api/my/quizzes'))['quizzes'][0]['metrics'];
        $this->assertSame([1, 1, 5.0, 1], [$metrics['completions'], $metrics['uniqueTakers'], $metrics['ratingAverage'], $metrics['ratingCount']]);
        $this->assertSame(['average' => 5.0, 'count' => 1], $this->json($s->get("/api/quizzes/$quiz"))['quiz']['rating']);
        $listed = array_column($this->json($s->get('/api/quizzes?type=community'))['quizzes'], null, 'id')[$quiz];
        $this->assertSame(['average' => 5.0, 'count' => 1], $listed['rating']);
        $this->assertSame(1, $this->json($s->get('/api/creators/' . $this->userId('m@example.test')))['creator']['quizzes'][0]['ratingCount']);
        $this->assertSame(5.0, $this->json($s->get('/api/leaderboard/creators'))['leaderboard']['entries'][0]['averageRating']);
    }

    public function testAnAdministratorStaysInAGroupButIsNotCounted(): void
    {
        $adm = $this->admin(); $s = $this->student(); $t = $this->student();
        $g = $this->json($adm->post('/api/study-groups', ['name' => 'Class']), 201);
        foreach ([$s, $t] as $c) { $this->json($c->post('/api/study-groups/join', ['code' => $g['code']])); }
        $detail = $this->json($s->get("/api/study-groups/{$g['id']}"))['group'];
        $this->assertSame([2, 3], [$detail['memberCount'], count($detail['members'])]);
        $this->assertSame(2, $this->json($s->get('/api/study-groups'))['groups'][0]['members']);
        $this->assertSame(2, $this->json($adm->get('/api/admin/study-groups'))['groups'][0]['members']);
    }

    public function testStudyingTogetherCountsStudentsOnly(): void
    {
        $adm = $this->admin();
        $people = [$adm, $this->student(), $this->student()];
        $beat = function (Client $c): array {
            $this->json($c->put('/api/study/settings', ['together' => true]));
            $this->json($c->post('/api/study/sessions', ['rhythm' => 'pomodoro']), 201);
            return $this->json($c->post('/api/study/presence'));
        };
        foreach ($people as $c) { $last = $beat($c); }
        $this->assertSame([null, 3], [$last['count'], $last['below']], 'two students: still under three, the answer keeps its shape');
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM study_presence'));
        $this->assertSame(3, $beat($this->student())['count']);
    }
}
