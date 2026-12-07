<?php
declare(strict_types=1);

use AryaHub\Modules\Quiz\QuizImport;
use AryaHub\Modules\Quiz\QuizSchema;

/** The chatbot exchange format, the new question types, saving, publishing modes and moderation. */
final class QuizAiTest extends ApiTestCase
{
    /** @return array<string, mixed> one question of every type */
    private function quiz(string $title = 'Animals'): array
    {
        return ['schema' => 'aryahub.quiz.v1', 'title' => $title, 'language' => 'en', 'level' => 'easy', 'topic' => 'Vocabulary', 'questions' => [
            ['type' => 'multiple_choice', 'text' => 'Which one barks?', 'options' => ['Cat', 'Dog', 'Cow'], 'answer' => 'Dog', 'explanation' => 'Dogs bark.', 'hint' => 'A pet.'],
            ['type' => 'true_false', 'text' => 'A whale is a fish.', 'answer' => false],
            ['type' => 'fill_blank', 'text' => 'The opposite of big is ___.', 'answers' => ['small', 'little']],
            ['type' => 'matching', 'text' => 'Match the word and the meaning.', 'pairs' => [['left' => 'cat', 'right' => 'گربه'], ['left' => 'dog', 'right' => 'سگ'], ['left' => 'cow', 'right' => 'گاو']]],
            ['type' => 'ordering', 'text' => 'From smallest to largest.', 'items' => ['ant', 'cat', 'horse', 'whale']],
        ]];
    }

    private function save(Client $c, ?array $quiz = null, array $more = []): array { return $this->json($c->post('/api/quiz-ai/save', ['quiz' => $quiz ?? $this->quiz()] + $more), 201); }

    private function codes(string $text): array
    {
        $parsed = QuizImport::parse($text);
        if ($parsed['data'] === null) { return [$parsed['error']]; }
        return array_map(static fn(array $e): string => ($e['question'] === null ? '' : $e['question'] . ':') . $e['code'], QuizImport::check($parsed['data'])['errors']);
    }

    public function testTheParserForgivesWhatChatbotsUsuallyDo(): void
    {
        $json = (string) json_encode($this->quiz(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $clean = QuizImport::check($this->quiz())['quiz'];
        $variants = [
            'plain' => $json,
            'fenced with chatter' => "حتماً! این کوییز شماست:\n```json\n$json\n```\nموفق باشید.",
            'byte order mark' => "\u{FEFF}$json",
            'trailing commas' => (string) preg_replace('/(["\]a-z0-9])(\s*\n\s*[}\]])/u', '$1,$2', $json),
            'smart quotes' => (string) preg_replace('/"((?:[^"\\\\]|\\\\.)*)"/u', '“$1”', $json),
        ];
        foreach ($variants as $name => $text) {
            $res = QuizImport::parse($text);
            $this->assertTrue($res['data'] !== null, "$name did not parse: " . $res['error']);
            $this->assertSame($clean, QuizImport::check($res['data'])['quiz'], $name);
        }
        $quoted = QuizImport::parse('{"title": "He said “hi”, then left", "x": [1,],}');
        $this->assertSame('He said “hi”, then left', $quoted['data']['title'], 'quotes inside a string are text, not syntax');
        $this->assertSame(['JSON_NOT_FOUND'], $this->codes('I cannot do that.'));
        $this->assertSame(['JSON_INVALID'], $this->codes('{"title": "x", "questions": [ {'. '"type": } ]}'));
        $this->assertSame(['TOO_LARGE'], $this->codes(str_repeat('a', QuizImport::MAX_BYTES + 1)));
        $this->assertSame(['JSON_INVALID'], $this->codes(str_repeat('{"a":', 60) . '1' . str_repeat('}', 60)), 'absurd nesting is refused');
    }

    public function testProblemsAreReportedPerQuestion(): void
    {
        $bad = $this->quiz();
        $bad['questions'][0]['answer'] = 'Horse';
        $bad['questions'][1]['answer'] = 'maybe';
        $bad['questions'][2]['text'] = 'No blank here';
        $bad['questions'][3]['pairs'][1]['right'] = 'گربه';
        $bad['questions'][4]['items'] = ['only one'];
        $bad['questions'][] = ['type' => 'essay', 'text' => 'x'];
        $bad['questions'][] = ['type' => 'multiple_choice', 'text' => 'x', 'options' => ['a', 'A'], 'answer' => 'a'];
        $this->assertSame(['1:ANSWER_NOT_IN_OPTIONS', '2:ANSWER_BOOLEAN', '3:BLANK_MISSING', '4:PAIR_DUPLICATE', '5:ITEMS', '6:TYPE', '7:OPTION_DUPLICATE'],
            $this->codes((string) json_encode($bad, JSON_UNESCAPED_UNICODE)));
        $this->assertSame(['SCHEMA', 'TITLE', 'LANGUAGE', 'LEVEL', 'QUESTIONS_MISSING'], $this->codes('{"schema":"other","language":"English!","level":"insane","questions":[]}'));
        $many = $this->quiz();
        $many['questions'] = array_fill(0, QuizImport::MAX_QUESTIONS + 1, $many['questions'][1]);
        $this->assertSame(['TOO_MANY_QUESTIONS'], $this->codes((string) json_encode($many)));
        $long = $this->quiz();
        $long['questions'][0]['hint'] = str_repeat('x', 501);
        $this->assertSame(['1:TOO_LONG'], $this->codes((string) json_encode($long)));
    }

    public function testTheFormatSurvivesStorageAndExport(): void
    {
        $adm = $this->admin();
        $saved = $this->save($adm, null, ['publish' => true]);
        $this->assertSame(['published', 'official'], [$saved['status'], $saved['access']]);
        $out = $this->json($adm->get("/api/admin/quizzes/{$saved['quizId']}/json"))['quiz'];
        $this->assertSame(QuizImport::check($this->quiz())['quiz'], QuizImport::check($out)['quiz']);
        $def = $this->json($adm->get("/api/admin/quizzes/{$saved['quizId']}/versions/1/export"));
        $this->assertSame([], QuizSchema::validate(array_filter($def, static fn(mixed $v): bool => $v !== null)), 'the stored definition still validates');
        $this->assertSame(['single_choice', 'true_false', 'fill_blank', 'matching', 'ordering'], array_column($def['questions'], 'type'));
        $draft = $this->save($adm, $this->quiz('Draft'));
        $this->assertSame('draft', $draft['status']);
    }

    public function testAllTypesAreAnsweredAndGradedByTheServer(): void
    {
        $adm = $this->admin();
        $id = $this->save($adm, null, ['publish' => true])['quizId'];
        foreach ([true, false] as $right) {
            $s = $this->student();
            $a = $this->json($s->post("/api/quizzes/$id/attempts"), 201)['attempt'];
            $this->assertSame('en', $a['language']);
            $q = array_column($a['questions'], null, 'type');
            $this->assertSame('A pet.', $q['single_choice']['hint']);
            $this->assertSame([], $q['fill_blank']['options'], 'accepted answers stay on the server');
            $raw = (string) json_encode($a);
            foreach (['"correct"', 'little', '"match"', '"right"'] as $secret) { $this->assertNotContains($secret, $raw); }
            $this->assertTrue(array_column($q['ordering']['options'], 'text') !== ['ant', 'cat', 'horse', 'whale'], 'never handed out solved');

            $opt = array_column($q['single_choice']['options'], 'id', 'text');
            $choice = array_column($q['matching']['choices'], 'id', 'text');
            $left = array_column($q['matching']['options'], 'id', 'text');
            $item = array_column($q['ordering']['options'], 'id', 'text');
            $matches = [$left['cat'] => $choice['گربه'], $left['dog'] => $choice[$right ? 'سگ' : 'گاو'], $left['cow'] => $choice[$right ? 'گاو' : 'سگ']];
            $order = [$item['ant'], $item[$right ? 'cat' : 'horse'], $item[$right ? 'horse' : 'cat'], $item['whale']];
            $put = fn(string $qid, array $answer) => $s->put("/api/attempts/{$a['attemptId']}/answers/$qid", ['answer' => $answer]);
            $this->assertSame(422, $put($q['matching']['id'], ['matches' => [$left['cat'] => 'ffffffffffffffff']])->status);
            $this->assertSame(400, $put($q['matching']['id'], ['matches' => [$left['cat'] => $choice['سگ'], $left['dog'] => $choice['سگ']]])->status);
            $this->assertSame(400, $put($q['ordering']['id'], ['order' => [$item['ant']]])->status);
            $this->assertSame(422, $put($q['ordering']['id'], ['order' => [$item['ant'], $item['cat'], $item['horse'], 'nope']])->status);
            foreach ([['single_choice', ['optionIds' => [$opt[$right ? 'Dog' : 'Cat']]]], ['fill_blank', ['text' => $right ? ' Little ' : 'huge']], ['matching', ['matches' => $matches]], ['ordering', ['order' => $order]]] as [$type, $answer]) {
                $this->assertSame(200, $put($q[$type]['id'], $answer)->status, $type);
            }
            $this->assertSame($matches, $this->json($s->get("/api/attempts/{$a['attemptId']}"))['attempt']['answers'][$q['matching']['id']]['matches'], 'a saved pairing comes back');
            $res = $this->json($s->post("/api/attempts/{$a['attemptId']}/submit", []))['result'];
            $this->assertSame($right ? [4, 0, 1] : [0, 4, 1], [$res['correct'], $res['incorrect'], $res['unanswered']]);
            $r = array_column($res['questions'], null, 'type');
            $this->assertSame(['small', 'little'], $r['fill_blank']['acceptedAnswers']);
            $this->assertSame(['ant', 'cat', 'horse', 'whale'], $r['ordering']['correctOrder']);
            $this->assertSame($right ? 'سگ' : 'گاو', $r['matching']['pairs'][1]['chosen']);
            $this->assertSame('سگ', $r['matching']['pairs'][1]['right']);
        }
        $types = array_column($this->db->all("SELECT COALESCE(JSON_VALUE(metadata, '$.kind'), question_type) AS t FROM questions"), 't');
        sort($types);
        $this->assertSame(['fill_blank', 'matching', 'ordering', 'single_choice', 'true_false'], $types);
        $items = $adm->get('/api/admin/export/items?format=csv')->contents();
        foreach (['matching', 'ordering', 'fill_blank'] as $type) { $this->assertContains($type, $items, 'exports name the real type'); }
    }

    public function testAStudentQuizIsTheirsAtOnceAndPublicOnlyAfterApproval(): void
    {
        $adm = $this->admin();
        $maker = $this->student('maker@example.test', 'Maker Person');
        $other = $this->student('other@example.test', 'Other Person');
        $saved = $this->save($maker, null, ['publish' => true]);   // the flag is ignored for students
        $id = $saved['quizId'];
        $this->assertSame('review', $saved['access']);
        $this->assertSame('community', $this->db->value('SELECT quiz_type FROM quizzes WHERE id = ?', [$id]));
        $this->assertSame(201, $maker->post("/api/quizzes/$id/attempts")->status, 'the creator can take it right away');
        $this->assertSame(404, $other->get("/api/quizzes/$id")->status);
        $this->assertSame(404, $other->post("/api/quizzes/$id/attempts")->status);
        $this->assertNotContains($id, $other->get('/api/quizzes')->body);
        $queue = $this->json($adm->get('/api/admin/moderation/queue'))['queue'];
        $this->assertSame([$id, false, 5], [$queue[0]['quizId'], $queue[0]['isRevision'], $queue[0]['questionCount']]);
        $this->assertSame(200, $adm->post("/api/admin/moderation/quizzes/$id/approve", [])->status);
        $detail = $this->json($other->get("/api/quizzes/$id"))['quiz'];
        $this->assertSame(['Maker P.', false], [$detail['creator']['displayName'], $detail['own']]);
        $this->assertSame(201, $other->post("/api/quizzes/$id/reports", ['reason' => 'wrong answer'])->status);
        $this->assertSame(403, $other->post("/api/admin/moderation/quizzes/$id/hide", [])->status);
        $this->assertSame(204, $adm->post("/api/admin/moderation/quizzes/$id/hide", [])->status);
        $this->assertSame(404, $other->get("/api/quizzes/$id")->status);
        $this->assertSame(200, $maker->get("/api/quizzes/$id")->status);
    }

    public function testThePublishingModeIsTheAdminsChoice(): void
    {
        $adm = $this->admin();
        $s = $this->student();
        $this->assertSame(['available' => true, 'mode' => 'review'], $this->json($adm->get('/api/admin/settings/community-publishing')));
        $this->assertSame(403, $s->put('/api/admin/settings/community-publishing', ['mode' => 'direct'])->status);
        $this->assertSame(400, $adm->put('/api/admin/settings/community-publishing', ['mode' => 'anything'])->status);
        $this->assertSame('review', $this->json($s->get('/api/quiz-ai/info'))['publishing']);
        $this->assertSame(200, $adm->put('/api/admin/settings/community-publishing', ['mode' => 'direct'])->status);
        $this->assertSame('direct', $this->json($s->get('/api/quiz-ai/info'))['publishing']);
        $saved = $this->save($s);
        $this->assertSame('public', $saved['access']);
        $this->assertSame(200, $this->student()->get("/api/quizzes/{$saved['quizId']}")->status);
        $tiny = $this->quiz('Tiny');
        $tiny['questions'] = [$tiny['questions'][0]];
        $small = $this->save($s, $tiny);
        $this->assertSame(['private', 'TOO_FEW_QUESTIONS'], [$small['access'], $small['reason']]);
    }

    public function testBeforeTheMigrationReviewIsTheOnlyModeAndNothingBreaks(): void
    {
        $adm = $this->admin();
        $this->db->exec("DELETE FROM schema_migrations WHERE name = '013_app_settings.sql'");
        try {
            $this->assertSame(['available' => false, 'mode' => 'review'], $this->json($adm->get('/api/admin/settings/community-publishing')));
            $r = $adm->put('/api/admin/settings/community-publishing', ['mode' => 'direct']);
            $this->assertSame([409, 'MIGRATION_PENDING'], [$r->status, $r->decoded()['error']['code']]);
            $this->assertSame('review', $this->save($this->student())['access']);
        } finally {
            $this->db->exec("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('013_app_settings.sql', ?, UTC_TIMESTAMP(3))", [hash_file('sha256', dirname(__DIR__) . '/database/migrations/013_app_settings.sql')]);
        }
    }

    public function testAccessLimitsAndHostileText(): void
    {
        $this->assertSame(401, $this->client()->post('/api/quiz-ai/save', ['quiz' => $this->quiz()])->status);
        $this->assertSame(401, $this->client()->post('/api/quiz-ai/check', ['text' => '{}'])->status);
        $s = $this->student();
        $this->assertSame(403, $s->get('/api/admin/quizzes/01900000-0000-7000-8000-000000000000/json')->status);
        $check = $this->json($s->post('/api/quiz-ai/check', ['text' => 'secret words of a student, no json']));
        $this->assertSame(['valid' => false, 'errors' => [['question' => null, 'code' => 'JSON_NOT_FOUND', 'value' => null]], 'quiz' => null], $check);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quizzes'));
        $this->assertSame(400, $s->post('/api/quiz-ai/save', ['quiz' => 'text'])->status);
        $this->assertSame(400, $s->post('/api/quiz-ai/save', ['quiz' => ['title' => 'x']])->status);
        $this->assertSame(400, $s->post('/api/quiz-ai/save', ['quiz' => $this->quiz(), 'type' => 'official'])->status, 'no mass assignment');
        // Markup is kept as plain text (the pages build text nodes only); unknown fields never reach storage.
        $xss = $this->quiz('<img src=x onerror=alert(1)>');
        $xss['raw'] = 'the chatbot said many things';
        $id = $this->save($s, $xss)['quizId'];
        $this->assertSame('<img src=x onerror=alert(1)>', $this->db->value('SELECT title FROM quizzes WHERE id = ?', [$id]));
        $this->assertNotContains('many things', (string) json_encode($this->db->all('SELECT settings FROM quiz_versions')));
    }

    public function testSavingAndCheckingAreLimitedPerHour(): void
    {
        $this->boot(['rate_limit_enabled' => true]);
        $s = $this->student();
        $statuses = [];
        for ($i = 0; $i < 16; $i++) { $statuses[] = $s->post('/api/quiz-ai/save', ['quiz' => ['title' => 'x']])->status; }
        $this->assertSame([...array_fill(0, 15, 400), 429], $statuses);
    }
}
