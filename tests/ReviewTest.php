<?php
declare(strict_types=1);

use AryaHub\Core\Clock;

/** Mistake notebook, spaced repetition, flashcards, daily mission and next step. */
final class ReviewTest extends ApiTestCase
{
    private function at(string $t): void { Clock::freeze(new DateTimeImmutable($t, new DateTimeZone('UTC'))); }
    private function deck(Client $c, string $query = 'scope=all'): array { return $this->json($c->get("/api/review/cards?$query"))['cards']; }
    private function today(Client $c): array { return $this->json($c->get('/api/review/today')); }
    private function box(string $qid): ?int { $v = $this->db->value('SELECT box FROM review_items WHERE question_id = ?', [$qid]); return $v === null ? null : (int) $v; }

    public function testWrongAnswersEnterTheNotebookAndIntervalsGrowUntilMastered(): void
    {
        $this->at('2026-05-01 08:00:00');
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm); $s = $this->student();
        $this->assertSame([], $this->deck($s));
        $this->takeQuiz($s, $quiz, false);
        $this->assertSame(4, $this->count('SELECT COUNT(*) FROM review_items'));
        $this->assertSame([], $this->deck($s, 'scope=due'), 'first due tomorrow');
        $this->at('2026-05-02 09:00:00');
        $due = $this->deck($s, 'scope=due');
        $this->assertSame(4, count($due));
        $this->assertTrue($due[0]['answer'] !== []);
        $card = $due[0]['questionId'];
        $days = [3, 7, 14, 30];
        foreach ($days as $i => $d) {
            $this->assertSame(['saved' => true], $this->json($s->post('/api/review/answer', ['questionId' => $card, 'known' => true])));
            $this->assertSame($i + 1, $this->box($card));
            $this->assertSame(Clock::plus("+$d days"), $this->db->value('SELECT due_at FROM review_items WHERE question_id = ?', [$card]));
        }
        $this->json($s->post('/api/review/answer', ['questionId' => $card, 'known' => false]));
        $this->assertSame(0, $this->box($card), 'not known goes back to the start');
        for ($i = 0; $i < 5; $i++) { $this->json($s->post('/api/review/answer', ['questionId' => $card, 'known' => true])); }
        $this->assertSame(null, $this->box($card), 'mastered items leave');
        $this->takeQuiz($s, $quiz, true);
        $this->assertSame([1, 1, 1], array_map(static fn(array $r): int => (int) $r['box'], $this->db->all('SELECT box FROM review_items')), 'a right answer in a quiz counts too');
    }

    public function testSwitchAndDailyLimitBelongToTheStudent(): void
    {
        $this->at('2026-05-01 08:00:00');
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm); $s = $this->student();
        $this->assertSame(400, $s->put('/api/review/settings', ['enabled' => true, 'dailyCap' => 1])->status);
        $this->json($s->put('/api/review/settings', ['enabled' => false, 'dailyCap' => 5]));
        $this->takeQuiz($s, $quiz, false);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM review_items'), 'switched off records nothing');
        $this->json($s->put('/api/review/settings', ['enabled' => true, 'dailyCap' => 5]));
        $this->takeQuiz($s, $quiz, false);
        $this->takeQuiz($s, $this->publishQuiz($adm), false);
        $this->at('2026-05-02 09:00:00');
        $this->assertSame([5, 8], [$this->today($s)['review']['due'], $this->today($s)['review']['total']]);
        $this->assertSame(5, count($this->deck($s, 'scope=due')));
        foreach ($this->deck($s, 'scope=due') as $c) { $this->json($s->post('/api/review/answer', ['questionId' => $c['questionId'], 'known' => true])); }
        $this->assertSame([], $this->deck($s, 'scope=due'), 'the day is full');
        $this->assertSame(8, count($this->deck($s)), 'free practice stays open');
    }

    public function testAnswersAreShownOnlyToThoseWhoAlreadySawThem(): void
    {
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $hidden = $this->publishQuiz($adm, $this->sampleQuiz(['show_answers_after_submit' => false]));
        $s = $this->student(); $other = $this->student();
        $this->assertSame([], $this->deck($s, "scope=quiz&quizId=$quiz"), 'no flashcards before the first submission');
        $this->takeQuiz($s, $quiz, false);
        $this->takeQuiz($s, $hidden, false);
        $this->assertSame(4, count($this->deck($s, "scope=quiz&quizId=$quiz")));
        $this->assertSame([], $this->deck($s, "scope=quiz&quizId=$hidden"));
        $this->assertSame(4, $this->count('SELECT COUNT(*) FROM review_items'), 'a quiz that hides answers never enters the notebook');
        $qid = $this->deck($s)[0]['questionId'];
        $this->assertSame(404, $other->post('/api/review/answer', ['questionId' => $qid, 'known' => true])->status);
        $this->assertSame(404, $other->delete("/api/review/items/$qid")->status, 'another student\'s card is not there');
        $this->assertSame(401, $this->client()->get('/api/review/cards')->status);
        $this->assertSame(204, $s->delete("/api/review/items/$qid")->status);
        $this->assertSame(3, count($this->deck($s)));
    }

    public function testMissionCountdownAndNextStepExplainThemselves(): void
    {
        $this->at('2026-05-01 08:00:00');
        $adm = $this->admin(); $s = $this->student();
        $this->assertSame('none', $this->today($s)['next']['reason']);
        $this->json($s->post('/api/workspace/tasks', ['title' => 'Late', 'dueAt' => '2026-04-30T08:00:00Z']), 201);
        $t = $this->today($s);
        $this->assertSame(['task_overdue', 'Late', false], [$t['next']['reason'], $t['mission']['task']['title'], $t['mission']['done']]);
        $this->takeQuiz($s, $this->publishQuiz($adm), false);
        $this->at('2026-05-02 09:00:00');
        $t = $this->today($s);
        $this->assertSame(['review_due', 4], [$t['next']['reason'], $t['next']['count']]);
        $this->json($adm->post('/api/admin/exams', ['title' => 'Midterm', 'examAt' => '2026-05-04T08:00:00Z', 'status' => 'published', 'visibility' => 'platform']), 201);
        $t = $this->today($s);
        $this->assertSame(['exam_soon', 2], [$t['next']['reason'], $t['next']['days']]);
        $this->assertSame('Midterm', $t['exams'][0]['title']);
    }

    public function testOneRestDayAWeekDoesNotEndTheGentleStreak(): void
    {
        $s = $this->student();
        $adm = $this->admin();
        $quiz = $this->publishQuiz($adm);
        foreach (['2026-05-01', '2026-05-02', '2026-05-04', '2026-05-05'] as $day) { $this->at("$day 08:00:00"); $this->takeQuiz($s, $quiz); }
        $this->assertSame(4, $this->today($s)['streak']);
        $this->at('2026-05-09 08:00:00');
        $this->assertSame(0, $this->today($s)['streak']);
    }

    public function testBeforeTheMigrationQuizzesWorkAndTheNotebookIsOff(): void
    {
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm); $s = $this->student();
        $this->db->exec("DELETE FROM schema_migrations WHERE name = '014_review.sql'");
        try {
            $this->takeQuiz($s, $quiz, false);
            $t = $this->today($s);
            $this->assertSame([false, 0, 0], [$t['review']['available'], $t['review']['due'], $t['review']['total']]);
            $this->assertSame([], $this->deck($s));
            $cards = $this->deck($s, "scope=quiz&quizId=$quiz");
            $this->assertSame(4, count($cards), 'flashcards of a quiz still work');
            $this->assertSame(['saved' => false], $this->json($s->post('/api/review/answer', ['questionId' => $cards[0]['questionId'], 'known' => false])));
            $this->assertSame([409, 409], [$s->put('/api/review/settings', ['enabled' => true, 'dailyCap' => 20])->status, $s->delete("/api/review/items/{$cards[0]['questionId']}")->status]);
        } finally {
            $this->db->exec("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('014_review.sql', ?, UTC_TIMESTAMP(3))", [hash_file('sha256', dirname(__DIR__) . '/database/migrations/014_review.sql')]);
        }
    }
}
