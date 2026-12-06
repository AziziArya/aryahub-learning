<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Clock;
use AryaHub\Modules\Quiz\AnswerHistory;

/** D3: every answer save that changes the stored answer is kept in answer_saves (migration 010), with time on screen. Never any text. */
final class AnswerHistoryTest extends ApiTestCase
{
    /** @return array{0: Client, 1: string, 2: array<string, array<string, mixed>>} student, attempt id, questions by prompt */
    private function begin(): array
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $quiz = $this->publishQuiz($this->admin());
        $s = $this->student('h@example.test');
        $a = $this->json($s->post("/api/quizzes/$quiz/attempts"), 201)['attempt'];
        return [$s, $a['attemptId'], array_column($a['questions'], null, 'prompt')];
    }

    private function save(Client $s, string $attempt, string $qid, mixed $answer, ?int $ms = null): int
    {
        $body = ['answer' => $answer];
        if ($ms !== null) { $body['visibleMs'] = $ms; }
        return $s->put("/api/attempts/$attempt/answers/$qid", $body)->status;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $attempt): array
    {
        return $this->db->all('SELECT question_id, seq, action, option_ids, visible_ms, source, saved_at FROM answer_saves WHERE attempt_id = ? ORDER BY seq', [$attempt]);
    }

    public function testEachSaveThatChangesTheAnswerIsRecordedInOrder(): void
    {
        [$s, $att, $q] = $this->begin();
        $one = $q['Which layer routes packets?'];
        [$x, $y] = [$one['options'][0]['id'], $one['options'][1]['id']];
        $many = $q['Pick the private IPv4 ranges'];
        [$m0, $m2] = [$many['options'][0]['id'], $many['options'][2]['id']];

        Clock::advance('+4 seconds');
        $this->assertSame(200, $this->save($s, $att, $one['id'], ['optionIds' => [$x]], 3500));
        $this->assertSame(200, $this->save($s, $att, $one['id'], ['optionIds' => [$x]]), 'the same answer again');
        Clock::advance('+2 seconds');
        $this->assertSame(200, $this->save($s, $att, $one['id'], ['optionIds' => [$y]], 1500));
        $this->assertSame(200, $this->save($s, $att, $one['id'], null));
        $this->assertSame(200, $this->save($s, $att, $one['id'], null), 'clearing an empty answer');
        $this->assertSame(200, $this->save($s, $att, $many['id'], ['optionIds' => [$m0, $m2]]));
        $this->assertSame(200, $this->save($s, $att, $many['id'], ['optionIds' => [$m2, $m0]]), 'the same options in another order');

        $r = $this->rows($att);
        $this->assertSame([1, 2, 3, 4], array_map(static fn(array $x): int => (int) $x['seq'], $r));
        $this->assertSame(['set', 'change', 'clear', 'set'], array_column($r, 'action'), 'repeats and no-op clears add nothing');
        $this->assertSame([$one['id'], $one['id'], $one['id'], $many['id']], array_column($r, 'question_id'));
        $this->assertSame([[$x], [$y], null, [$m0, $m2]], array_map(static fn(array $x): ?array => $x['option_ids'] === null ? null : json_decode((string) $x['option_ids'], true), $r));
        $this->assertSame([3500, 1500, null, null], array_column($r, 'visible_ms'));
        $this->assertSame(['autosave'], array_values(array_unique(array_column($r, 'source'))));
        $this->assertSame(['2026-05-10 10:00:04.000', '2026-05-10 10:00:06.000'], [$r[0]['saved_at'], $r[1]['saved_at']]);
    }

    public function testShortAnswerTextIsNeverKept(): void
    {
        [$s, $att, $q] = $this->begin();
        $short = $q['Default HTTPS port?'];
        $this->assertSame(200, $this->save($s, $att, $short['id'], ['text' => 'zebra-history-marker']));
        $this->assertSame(200, $this->save($s, $att, $short['id'], ['text' => 'zebra-history-other']));
        $r = $this->rows($att);
        $this->assertSame(['set', 'change'], array_column($r, 'action'), 'a changed text is a change');
        $this->assertSame([null, null], array_column($r, 'option_ids'));
        $dump = json_encode($this->db->all('SELECT * FROM answer_saves'), JSON_THROW_ON_ERROR);
        $this->assertNotContains('zebra', $dump, 'no short-answer text in the history');
    }

    public function testTimeOnScreenIsCappedAndValidated(): void
    {
        [$s, $att, $q] = $this->begin();
        $id = $q['TCP is connectionless.']['id'];
        [$t, $f] = [$q['TCP is connectionless.']['options'][0]['id'], $q['TCP is connectionless.']['options'][1]['id']];
        Clock::advance('+2 seconds');
        $this->assertSame(200, $this->save($s, $att, $id, ['optionIds' => [$t]], 999999));
        Clock::advance('+1 second');
        $this->assertSame(200, $this->save($s, $att, $id, ['optionIds' => [$f]], 50000));
        $this->assertSame([2000, 1000], array_column($this->rows($att), 'visible_ms'), 'never longer than since the attempt started, then since the previous save of the question');

        foreach ([-1, 1.5, '100', true, AnswerHistory::MAX_VISIBLE_MS + 1] as $bad) {
            $r = $s->put("/api/attempts/$att/answers/$id", ['answer' => ['optionIds' => [$t]], 'visibleMs' => $bad]);
            $this->assertSame(400, $r->status, 'visibleMs ' . var_export($bad, true));
            $this->assertSame('visibleMs', $r->decoded()['error']['details'][0]['field'] ?? null);
        }
        $this->assertSame(400, $s->put("/api/attempts/$att/answers/$id", ['answer' => null, 'other' => 1])->status, 'unknown keys are refused');
        $this->assertSame(400, $s->put("/api/attempts/$att/answers/$id", ['visibleMs' => 10])->status, 'answer is required');
        $this->assertSame(2, count($this->rows($att)), 'refused saves record nothing');
    }

    public function testTheSubmitBatchIsRecordedWithoutTime(): void
    {
        [$s, $att, $q] = $this->begin();
        $one = $q['Which layer routes packets?'];
        Clock::advance('+1 second');
        $this->assertSame(200, $this->save($s, $att, $one['id'], ['optionIds' => [$one['options'][0]['id']]], 100));
        $this->json($s->post("/api/attempts/$att/submit", ['answers' => [$one['id'] => ['optionIds' => [$one['options'][1]['id']]]]]));
        $r = $this->rows($att);
        $this->assertSame([['set', 'autosave', 100], ['change', 'submit', null]], array_map(static fn(array $x): array => [$x['action'], $x['source'], $x['visible_ms']], $r));
    }

    public function testNothingIsRecordedUntilTheMigrationIsListed(): void
    {
        $row = $this->db->one('SELECT name, checksum, applied_at FROM schema_migrations WHERE name = ?', [AnswerHistory::MIGRATION]);
        $this->assertTrue($row !== null, '010 is applied in the test database');
        $this->db->exec('DELETE FROM schema_migrations WHERE name = ?', [AnswerHistory::MIGRATION]);
        try {
            $this->boot();
            [$s, $att, $q] = $this->begin();
            $one = $q['Which layer routes packets?'];
            $this->assertSame(200, $this->save($s, $att, $one['id'], ['optionIds' => [$one['options'][0]['id']]], 100), 'saving works as before');
            $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_answers WHERE attempt_id = ?', [$att]));
            $this->assertSame(0, $this->count('SELECT COUNT(*) FROM answer_saves'));
        } finally {
            $this->db->exec('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?,?,?)', [$row['name'], $row['checksum'], $row['applied_at']]);
        }
    }
}
