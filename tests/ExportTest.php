<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Clock;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Modules\Analytics\DatasetExporter;
use AryaHub\Modules\Analytics\ExportController;
use AryaHub\Modules\Quiz\AnswerHistory;

/** B5.1: pseudonymous research exports. Admin only, audited, students only, no direct identifiers, half-open UTC windows, capped. */
final class ExportTest extends ApiTestCase
{
    private const WINDOW = 'from=2026-05-01T00:00:00Z&to=2026-05-11T00:00:00Z';
    private const MARKERS = ['TASK-TITLE-MARKER', 'TASK-DESC-MARKER', 'NOTE-TITLE-MARKER', 'NOTE-BODY-MARKER', 'FEEDBACK-TITLE-MARKER', 'FEEDBACK-MESSAGE-MARKER',
        'REPORT-REASON-MARKER', 'zebra-short-answer', 'Alice Persona', 'Bob Persona', 'Carol Persona', 'Dave Persona', '@example.test', '203.0.113.', '198.51.100.', '192.0.2.'];

    private function export(Client $c, string $dataset, string $qs = self::WINDOW): Response { return $c->get("/api/admin/export/$dataset" . ($qs === '' ? '' : "?$qs")); }

    /** @return list<list<string>> rows including the header */
    private function csv(Response $r): array
    {
        $this->assertSame(200, $r->status, 'export failed: ' . $r->body);
        $lines = explode("\r\n", $r->contents());
        $this->assertSame('', array_pop($lines), 'every CSV line ends with CRLF');
        return array_map(static fn(string $l): array => str_getcsv($l, ',', '"', ''), $lines);
    }

    private function aid(string $email): string { return (string) $this->db->value('SELECT analytics_id FROM users WHERE email = ?', [$email]); }

    /** Alice and Bob active, Carol disabled, Dave suspended, plus one admin. All activity on 2026-05-10. @return array<string, mixed> */
    private function world(): array
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $quiz = $this->publishQuiz($adm);
        $alice = $this->student('alice@example.test', 'Alice Persona');
        $bob = $this->student('bob@example.test', 'Bob Persona');
        $carol = $this->student('carol@example.test', 'Carol Persona');
        $dave = $this->student('dave@example.test', 'Dave Persona');

        // Alice: an attempt whose short answer is free text that must never leave the server.
        $a = $this->json($alice->post("/api/quizzes/$quiz/attempts"), 201)['attempt'];
        foreach ($a['questions'] as $q) {
            if ($q['prompt'] === 'Default HTTPS port?') { $this->assertSame(200, $alice->put("/api/attempts/{$a['attemptId']}/answers/{$q['id']}", ['answer' => ['text' => 'zebra-short-answer']])->status); }
            if ($q['prompt'] === 'Pick the private IPv4 ranges') { $this->assertSame(200, $alice->put("/api/attempts/{$a['attemptId']}/answers/{$q['id']}", ['answer' => ['optionIds' => [$q['options'][0]['id'], $q['options'][2]['id']]]])->status); }
        }
        $this->json($alice->post("/api/attempts/{$a['attemptId']}/submit"));
        $this->takeQuiz($bob, $quiz, false);
        $this->takeQuiz($carol, $quiz);
        $this->takeQuiz($dave, $quiz);

        $task = $this->json($alice->post('/api/workspace/tasks', ['title' => 'TASK-TITLE-MARKER', 'description' => 'TASK-DESC-MARKER']), 201)['task'];
        $this->json($alice->patch("/api/workspace/tasks/{$task['id']}", ['status' => 'completed']));
        $note = $this->json($alice->post('/api/workspace/notes', ['title' => 'NOTE-TITLE-MARKER', 'content' => 'NOTE-BODY-MARKER']), 201)['note'];
        $this->json($alice->post('/api/feedback', ['category' => 'bug', 'title' => 'FEEDBACK-TITLE-MARKER', 'message' => 'FEEDBACK-MESSAGE-MARKER']), 201);
        $this->app['events']->record($this->userId('bob@example.test'), 'content_reported', null, 'quiz', $quiz, ['reason' => 'REPORT-REASON-MARKER']);

        $this->db->exec("UPDATE users SET account_status = 'disabled' WHERE email = 'carol@example.test'");
        $this->db->exec("UPDATE users SET account_status = 'suspended' WHERE email = 'dave@example.test'");
        return ['adm' => $adm, 'alice' => $alice, 'quiz' => $quiz, 'task' => $task['id'], 'note' => $note['id'], 'attempt' => $a['attemptId']];
    }

    public function testOnlyAdministratorsMayExportAndUnknownDatasetsAre404(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin(); $s = $this->student('s@example.test'); $anon = $this->client();
        foreach (array_keys(DatasetExporter::COLUMNS) as $ds) {
            $this->assertSame(401, $this->export($anon, $ds)->status, "anonymous $ds");
            $this->assertSame(403, $this->export($s, $ds)->status, "student $ds");
            $this->assertSame(200, $this->export($adm, $ds)->status, "admin $ds");
            $this->assertSame(405, $adm->post("/api/admin/export/$ds", [])->status, "$ds is read-only");
        }
        $this->assertSame('NOT_FOUND', $this->json($this->export($adm, 'users'), 404)['error']['code']);
        $this->assertSame('NOT_FOUND', $this->json($this->export($adm, '..%2Fusers'), 404)['error']['code']);
    }

    public function testNoDatasetContainsADirectIdentifierOrFreeText(): void
    {
        $w = $this->world();
        $secrets = self::MARKERS;
        foreach ($this->db->all('SELECT id, email, display_name FROM users') as $u) { array_push($secrets, $u['id'], $u['email'], $u['display_name']); }
        foreach (['devices', 'sessions'] as $t) { foreach ($this->db->all("SELECT id FROM $t") as $r) { $secrets[] = $r['id']; } }
        array_push($secrets, $w['task'], $w['note']);
        foreach (array_keys(DatasetExporter::COLUMNS) as $ds) {
            foreach (['csv', 'json'] as $format) {
                $body = $this->export($w['adm'], $ds, self::WINDOW . "&format=$format")->contents();
                $this->assertTrue(strlen($body) > 10, "$ds/$format is not empty");
                foreach ($secrets as $s) { $this->assertNotContains((string) $s, $body, "$ds/$format leaks '$s'"); }
                $this->assertSame(0, preg_match('/[a-z_]+:[0-9a-f]{8}-[0-9a-f-]{27}/', $body), "$ds/$format contains an idempotency key (they embed user ids)");
                foreach (['user_id', 'email', 'display_name', 'ip', 'device', 'session', 'title', 'message', 'answer_value'] as $col) {
                    $this->assertFalse(in_array($col, array_keys(DatasetExporter::COLUMNS[$ds]), true), "$ds has no $col column");
                }
            }
        }
    }

    public function testOnlyActiveAndSuspendedStudentsAreExported(): void
    {
        $w = $this->world();
        $rows = $this->csv($this->export($w['adm'], 'students'));
        $this->assertSame(['analytics_id', 'signup_month'], $rows[0]);
        $ids = array_column(array_slice($rows, 1), 0);
        sort($ids);
        $want = [$this->aid('alice@example.test'), $this->aid('bob@example.test'), $this->aid('dave@example.test')];
        sort($want);
        $this->assertSame($want, $ids, 'active and suspended students; the disabled student and the admin are left out');
        $this->assertSame(['2026-05'], array_values(array_unique(array_column(array_slice($rows, 1), 1))), 'only the month of sign-up');
        foreach (['quiz_attempts', 'quiz_answers', 'answer_events', 'events', 'xp', 'workspace_daily'] as $ds) {
            $body = $this->export($w['adm'], $ds)->contents();
            $this->assertNotContains($this->aid('carol@example.test'), $body, "$ds excludes the disabled student");
            $this->assertNotContains($this->aid('admin@example.test'), $body, "$ds excludes administrators");
        }
        $this->assertContains($this->aid('dave@example.test'), $this->export($w['adm'], 'quiz_attempts')->contents(), 'a suspended student keeps their history');
    }

    public function testHeadersFollowTheDocumentedColumnOrderAndJsonMatchesCsv(): void
    {
        $w = $this->world();
        foreach (DatasetExporter::COLUMNS as $ds => $cols) {
            $csv = $this->csv($this->export($w['adm'], $ds));
            $this->assertSame(array_keys($cols), $csv[0], "$ds CSV header");
            $r = $this->export($w['adm'], $ds, self::WINDOW . '&format=json');
            $this->assertContains('application/json', $r->headers['Content-Type']);
            $j = json_decode($r->contents(), true, 32, JSON_THROW_ON_ERROR);
            $this->assertSame($ds, $j['dataset']);
            $this->assertSame(['2026-05-01T00:00:00.000Z', '2026-05-11T00:00:00.000Z'], [$j['from'], $j['to']]);
            $this->assertSame(array_keys($cols), $j['columns']);
            $this->assertSame(count($csv) - 1, $j['rowCount']);
            $this->assertSame(count($csv) - 1, count($j['rows']));
            $this->assertSame((string) (count($csv) - 1), $r->headers['X-Export-Rows']);
            foreach ($j['rows'] as $row) { $this->assertSame(array_keys($cols), array_keys($row), "$ds JSON keys"); }
        }
    }

    public function testDatasetsCarryTheExpectedSignalsAndBlankPrivateIds(): void
    {
        $w = $this->world();
        $alice = $this->aid('alice@example.test');
        $att = json_decode($this->export($w['adm'], 'quiz_attempts', self::WINDOW . '&format=json')->contents(), true)['rows'];
        $this->assertSame(3, count($att), 'alice, bob, dave');
        $mine = array_values(array_filter($att, static fn(array $r): bool => $r['analytics_id'] === $alice))[0];
        $this->assertSame([$w['attempt'], $w['quiz'], 'official', 'submitted'], [$mine['attempt_id'], $mine['quiz_id'], $mine['quiz_type'], $mine['status']]);
        $this->assertSame('2026-05-10T10:00:00.000Z', $mine['started_at']);

        $ans = json_decode($this->export($w['adm'], 'quiz_answers', self::WINDOW . '&format=json')->contents(), true)['rows'];
        $aliceAns = array_values(array_filter($ans, static fn(array $r): bool => $r['analytics_id'] === $alice));
        $byType = array_column($aliceAns, null, 'question_type');
        $this->assertNull($byType['short_answer']['selected_option_ids'], 'a short answer exports no text and no ids');
        $this->assertSame(2, count(explode(';', (string) $byType['multiple_choice']['selected_option_ids'])));
        $this->assertSame(0, $byType['multiple_choice']['seconds_since_attempt_start']);

        $ev = json_decode($this->export($w['adm'], 'events', self::WINDOW . '&format=json')->contents(), true)['rows'];
        $by = static fn(string $name): array => array_values(array_filter($ev, static fn(array $r): bool => $r['event_name'] === $name));
        $this->assertNull($by('task_created')[0]['entity_id'], 'private record ids are blanked');
        $this->assertSame('task', $by('task_created')[0]['entity_type']);
        $this->assertSame($w['quiz'], $by('quiz_submitted')[0]['entity_id'], 'shared content ids are kept');
        $this->assertSame('{}', $by('content_reported')[0]['metadata'], 'the free-text report reason is dropped');
        $sub = json_decode($by('quiz_submitted')[0]['metadata'], true);
        $this->assertSame(['attemptId', 'percentage', 'timedOut', 'durationSeconds'], array_keys($sub));

        $xp = json_decode($this->export($w['adm'], 'xp', self::WINDOW . '&format=json')->contents(), true)['rows'];
        $taskXp = array_values(array_filter($xp, static fn(array $r): bool => $r['source_type'] === 'task'));
        $this->assertTrue($taskXp !== [] && $taskXp[0]['source_id'] === null, 'task ids never appear in the XP ledger export');
        $quizXp = array_values(array_filter($xp, static fn(array $r): bool => $r['source_type'] === 'quiz'));
        $this->assertSame($w['quiz'], $quizXp[0]['source_id']);

        $daily = json_decode($this->export($w['adm'], 'workspace_daily', self::WINDOW . '&format=json')->contents(), true)['rows'];
        $this->assertSame([['analytics_id' => $alice, 'date' => '2026-05-10', 'tasks_created' => 1, 'tasks_completed' => 1, 'notes_created' => 1, 'goals_created' => 0,
            'focus_sessions_completed' => 0, 'focus_minutes' => 0]], $daily, 'counts only, one row per student and active day');
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(Client $adm, string $dataset, string $qs = self::WINDOW): array
    {
        $r = $this->export($adm, $dataset, $qs . '&format=json');
        $this->assertSame(200, $r->status, "$dataset: " . $r->body);
        return json_decode($r->contents(), true, 32, JSON_THROW_ON_ERROR)['rows'];
    }

    public function testTheItemDictionaryDescribesTheQuestionsWithoutText(): void
    {
        $w = $this->world();
        $rows = $this->rowsOf($w['adm'], 'items');
        $this->assertSame(4, count($rows), 'one row per question of the version the students started');
        $body = $this->export($w['adm'], 'items')->contents();
        foreach ($this->sampleQuiz()['questions'] as $q) {
            $this->assertNotContains($q['prompt'], $body, 'no prompt text');
            $this->assertNotContains($q['explanation'], $body, 'no explanation text');
            foreach ($q['options'] ?? [] as $o) { $this->assertNotContains($o['text'], $body, 'no option text'); }
        }
        $vid = (string) $this->db->value('SELECT current_version_id FROM quizzes WHERE id = ?', [$w['quiz']]);
        foreach ($rows as $r) {
            $this->assertSame([$w['quiz'], $vid, 1, 'official', 'easy', null], [$r['quiz_id'], $r['quiz_version_id'], $r['version_number'], $r['quiz_type'], $r['quiz_difficulty'], $r['subject_id']]);
        }
        $by = array_column($rows, null, 'question_type');
        $correct = fn(string $qid): string => implode(';', array_column($this->db->all('SELECT id FROM question_options WHERE question_id = ? AND is_correct = 1 ORDER BY position', [$qid]), 'id'));
        $this->assertSame([3, 2, $correct($by['single_choice']['question_id'])], [$by['single_choice']['option_count'], $by['single_choice']['points'], $by['single_choice']['correct_option_ids']]);
        $this->assertSame([3, 2], [$by['multiple_choice']['option_count'], count(explode(';', (string) $by['multiple_choice']['correct_option_ids']))]);
        $this->assertSame($correct($by['multiple_choice']['question_id']), $by['multiple_choice']['correct_option_ids']);
        $this->assertSame([2, 1], [$by['true_false']['option_count'], count(explode(';', (string) $by['true_false']['correct_option_ids']))]);
        $this->assertSame([null, null], [$by['short_answer']['option_count'], $by['short_answer']['correct_option_ids']], 'accepted short answers are not options and are never exported');
        $pos = array_column($rows, 'position');
        sort($pos);
        $this->assertSame(range($pos[0], $pos[0] + 3), $pos);
        $this->assertSame(1, count($this->csv($this->export($w['adm'], 'items', 'from=2026-04-01T00:00:00Z&to=2026-04-10T00:00:00Z'))), 'no attempts in the window: header only');
    }

    public function testAnswersCarryTheAttemptNumberAndThePlaceOnScreen(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $quiz = $this->publishQuiz($adm, $this->sampleQuiz(['shuffle_questions' => true]));
        $s = $this->student('order@example.test');
        $this->takeQuiz($s, $quiz, false);
        $this->freezeAt('2026-05-10 11:00:00');
        $a = $this->json($s->post("/api/quizzes/$quiz/attempts"), 201)['attempt'];
        foreach ($a['questions'] as $q) {
            $ans = $q['type'] === 'short_answer' ? ['text' => '1'] : ['optionIds' => [$q['options'][0]['id']]];
            $this->assertSame(200, $s->put("/api/attempts/{$a['attemptId']}/answers/{$q['id']}", ['answer' => $ans])->status);
        }
        $shown = array_flip(array_column($a['questions'], 'id'));
        $rows = $this->rowsOf($adm, 'quiz_answers');
        $this->assertSame(8, count($rows));
        foreach ($rows as $r) {
            if ($r['attempt_id'] === $a['attemptId']) {
                $this->assertSame([2, $shown[$r['question_id']] + 1], [$r['attempt_number'], $r['display_order']], 'second attempt, place as shown to the student');
            } else {
                $this->assertSame(1, $r['attempt_number']);
                $this->assertTrue(is_int($r['display_order']) && $r['display_order'] >= 1 && $r['display_order'] <= 4);
            }
        }
    }

    public function testAnswerEventsFollowEveryChangeWithoutText(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $quiz = $this->publishQuiz($adm);
        $s = $this->student('ev@example.test');
        $a = $this->json($s->post("/api/quizzes/$quiz/attempts"), 201)['attempt'];
        $q = array_column($a['questions'], null, 'prompt');
        $one = $q['Which layer routes packets?'];
        $short = $q['Default HTTPS port?'];
        $put = fn(string $qid, array $answer, ?int $ms = null) => $this->assertSame(200, $s->put("/api/attempts/{$a['attemptId']}/answers/$qid", ['answer' => $answer] + ($ms === null ? [] : ['visibleMs' => $ms]))->status);
        Clock::advance('+3 seconds'); $put($one['id'], ['optionIds' => [$one['options'][0]['id']]], 2500);
        Clock::advance('+2 seconds'); $put($short['id'], ['text' => 'zebra-event-text']);
        Clock::advance('+1 second'); $put($one['id'], ['optionIds' => [$one['options'][1]['id']]], 900);

        $rows = $this->rowsOf($adm, 'answer_events');
        $this->assertSame(array_keys(DatasetExporter::COLUMNS['answer_events']), array_keys($rows[0]));
        $this->assertSame([[1, 'set', 'autosave'], [2, 'set', 'autosave'], [3, 'change', 'autosave']], array_map(static fn(array $r): array => [$r['seq'], $r['action'], $r['source']], $rows));
        $this->assertSame([$one['id'], $short['id'], $one['id']], array_column($rows, 'question_id'));
        $this->assertSame([$one['options'][0]['id'], null, $one['options'][1]['id']], array_column($rows, 'selected_option_ids'), 'option ids only, never text');
        $this->assertSame([2500, null, 900], array_column($rows, 'visible_ms'));
        $this->assertSame([3000, 2000, 1000], array_column($rows, 'ms_since_previous_save'));
        $this->assertSame([3, 5, 6], array_column($rows, 'seconds_since_attempt_start'));
        $this->assertSame(['2026-05-10T10:00:03.000Z', $this->aid('ev@example.test')], [$rows[0]['saved_at'], $rows[0]['analytics_id']]);
        $this->assertNotContains('zebra-event-text', $this->export($adm, 'answer_events')->contents());

        // Before migration 010 runs on the host the dataset is refused with a clear code (and nothing is audited).
        $row = $this->db->one('SELECT name, checksum, applied_at FROM schema_migrations WHERE name = ?', [AnswerHistory::MIGRATION]);
        $this->db->exec('DELETE FROM schema_migrations WHERE name = ?', [AnswerHistory::MIGRATION]);
        try {
            $before = $this->count('SELECT COUNT(*) FROM audit_log');
            $this->assertSame('MIGRATION_PENDING', $this->json($this->export($adm, 'answer_events'), 409)['error']['code']);
            $this->assertSame($before, $this->count('SELECT COUNT(*) FROM audit_log'));
            $this->assertSame(200, $this->export($adm, 'quiz_answers')->status, 'the other datasets do not need 010');
        } finally {
            $this->db->exec('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?,?,?)', [$row['name'], $row['checksum'], $row['applied_at']]);
        }
    }

    public function testTheExportPageOffersExactlyTheServerDatasets(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/pages/admin/export.js');
        $this->assertSame(1, preg_match('/const DATASETS = \[(.*?)\];/s', $js, $m));
        preg_match_all("/\['(\w+)', '/", $m[1], $ids);
        $this->assertSame(array_keys(DatasetExporter::COLUMNS), $ids[1], 'same datasets, same order');
        $this->assertContains('MIGRATION_PENDING:', $js);
    }

    public function testTheDataDictionaryListsEveryColumnInOrder(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__) . '/docs/analytics/dataset-dictionary.md');
        $this->assertSame(count(DatasetExporter::COLUMNS), preg_match_all('/^### `(\w+)`\n(.*?)(?=^##)/sm', $doc . "\n##", $sections, PREG_SET_ORDER));
        $documented = [];
        foreach ($sections as [, $name, $body]) {
            $lines = explode("\n", $body);
            $i = 0;
            while ($i < count($lines) && !str_starts_with($lines[$i], '| Column |')) { $i++; }
            $cols = [];
            for ($k = $i + 2; $k < count($lines) && str_starts_with($lines[$k], '|'); $k++) {
                foreach (explode(',', explode('|', $lines[$k])[1]) as $c) { $cols[] = trim($c); }
            }
            $documented[$name] = $cols;
        }
        $this->assertSame(array_map('array_keys', DatasetExporter::COLUMNS), $documented, 'docs/analytics/dataset-dictionary.md matches DatasetExporter::COLUMNS');
    }

    public function testTheWindowIsHalfOpenInUtc(): void
    {
        $this->freezeAt('2026-04-20 09:00:00');
        $this->student('w@example.test');
        $uid = $this->userId('w@example.test');
        $this->db->exec('DELETE FROM analytics_events');
        foreach (['2026-04-30 23:59:59.999' => 'goal_created', '2026-05-01 00:00:00' => 'task_created', '2026-05-10 23:59:59.999' => 'note_created', '2026-05-11 00:00:00' => 'focus_started'] as $at => $name) {
            $this->freezeAt($at); $this->app['events']->record($uid, $name);
        }
        $this->freezeAt('2026-05-12 08:00:00');
        // Sign in only now: a session idle for more than 14 days has expired. The admin's login_completed (2026-05-12) is outside the window and admins are never exported.
        $adm = $this->admin();
        $names = array_column(array_slice($this->csv($this->export($adm, 'events')), 1), 2);
        $this->assertSame(['task_created', 'note_created'], $names, 'from is included, to is excluded, rows are in time order');
        $this->assertSame(['task_created'], array_column(array_slice($this->csv($this->export($adm, 'events', 'from=2026-05-01T00:00:00Z&to=2026-05-01T00:00:00.001Z')), 1), 2));
        $this->assertSame(['note_created'], array_column(array_slice($this->csv($this->export($adm, 'events', 'from=2026-05-11T02:30:00%2B03:30&to=2026-05-11T00:00:00Z')), 1), 2),
            'offsets are converted to UTC before comparing');
    }

    public function testBadParametersAndTheRangeCapAreRefused(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        foreach (['from=2026-01-01T00:00:00Z&to=2026-05-01T00:00:00Z' => 'from', 'from=2026-05-02T00:00:00Z&to=2026-05-01T00:00:00Z' => 'to',
                  'from=yesterday' => 'from', 'format=xlsx' => 'format', 'format=json&bom=1' => 'bom', 'bom=2' => 'bom', 'limit=5' => 'limit'] as $qs => $field) {
            $e = $this->json($this->export($adm, 'events', $qs), 400)['error'];
            $this->assertSame('VALIDATION_ERROR', $e['code'], $qs);
            $this->assertSame($field, $e['details'][0]['field'], $qs);
        }
        $this->assertSame(200, $this->export($adm, 'events', 'from=2026-02-09T00:00:00Z&to=2026-05-10T00:00:00Z')->status, 'exactly 90 days is allowed');
        $this->assertSame(200, $this->export($adm, 'events', '')->status, 'defaults: the last 30 whole UTC days');
    }

    public function testTheRowCapIsCheckedBeforeAnythingIsSentOrAudited(): void
    {
        $this->world();
        $before = $this->count('SELECT COUNT(*) FROM audit_log');
        $c = new ExportController(new DatasetExporter($this->db, 2), $this->app['audit']);
        $req = new Request('GET', '/api/admin/export/events', ['from' => '2026-05-01T00:00:00Z', 'to' => '2026-05-11T00:00:00Z']);
        $req->principal = new Principal($this->userId('admin@example.test'), 'admin', 's');
        $e = $this->assertThrows(HttpException::class, static fn() => $c->export($req, ['dataset' => 'events']));
        $this->assertSame([422, 'EXPORT_TOO_LARGE'], [$e->status, $e->errorCode]);
        $this->assertSame($before, $this->count('SELECT COUNT(*) FROM audit_log'), 'a refused export is not audited');
        $this->assertSame(2, (new DatasetExporter($this->db, 2))->maxRows());
        $this->assertSame(DatasetExporter::MAX_ROWS, (new DatasetExporter($this->db))->maxRows());
    }

    public function testEveryExportIsAuditedWithoutItsData(): void
    {
        $w = $this->world();
        $this->db->exec('DELETE FROM audit_log');
        $rows = count($this->csv($this->export($w['adm'], 'quiz_attempts'))) - 1;
        $a = $this->db->one("SELECT actor_user_id, action, entity_type, entity_id, metadata FROM audit_log WHERE action = 'dataset.exported'");
        $this->assertSame([$this->userId('admin@example.test'), 'dataset', 'quiz_attempts'], [$a['actor_user_id'], $a['entity_type'], $a['entity_id']]);
        $this->assertSame(['from' => '2026-05-01T00:00:00.000Z', 'to' => '2026-05-11T00:00:00.000Z', 'format' => 'csv', 'rows' => $rows], json_decode((string) $a['metadata'], true));
        $this->assertSame(3, $rows);
        $seen = $this->json($w['adm']->get('/api/admin/audit?from=2026-05-01T00:00:00Z&to=2026-05-11T00:00:00Z'))['audit'][0];
        $this->assertSame(['dataset.exported', 'quiz_attempts'], [$seen['action'], $seen['entityId'] ?? null]);
        $this->assertSame(['csv', 3], [$seen['metadata']['format'] ?? null, $seen['metadata']['rows'] ?? null], 'the audit viewer shows format and row count');
        $this->assertSame(400, $this->export($w['adm'], 'events', 'format=xlsx')->status);
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM audit_log WHERE action = 'dataset.exported'"), 'a rejected request is not audited');
    }

    public function testCsvCellsAreSafeForSpreadsheetsAndUtf8(): void
    {
        foreach (['=1+1' => "'=1+1", '+cmd' => "'+cmd", '-x' => "'-x", '@SUM(A1)' => "'@SUM(A1)", "\tx" => "'\tx", '-5' => '-5', '-2.5' => '-2.5', 'a,b' => '"a,b"',
                  'say "hi"' => '"say ""hi"""', "line\nbreak" => "\"line\nbreak\"", 'آریاهاب' => 'آریاهاب', '=x,y' => "\"'=x,y\""] as $in => $out) {
            $this->assertSame($out, DatasetExporter::csvCell($in), "cell $in");
        }
        $this->assertSame('', DatasetExporter::csvCell(null));
        $this->assertSame('-7', DatasetExporter::csvCell(-7));
        $this->assertSame('1', DatasetExporter::csvCell(true));
        $this->assertSame('{}', DatasetExporter::eventMeta('xp_awarded', '{"a":1}'), 'unknown keys are dropped');
        $this->assertSame('{"amount":5,"reason":"quiz_completed"}', DatasetExporter::eventMeta('xp_awarded', '{"amount":5,"reason":"quiz_completed","secret":"x"}'));
        $this->assertSame('{}', DatasetExporter::eventMeta('content_reported', '{"reason":"free text"}'));
    }

    public function testDownloadHeadersAndTheOptionalByteOrderMark(): void
    {
        $w = $this->world();
        $plain = $this->export($w['adm'], 'students');
        $this->assertSame('text/csv; charset=utf-8', $plain->headers['Content-Type']);
        $this->assertSame('attachment; filename="aryahub-students-2026-05-01_2026-05-11.csv"', $plain->headers['Content-Disposition']);
        $this->assertSame('no-store, no-transform', $plain->headers['Cache-Control']);
        $this->assertTrue(str_starts_with($plain->contents(), 'analytics_id,'), 'no BOM by default');
        $this->assertTrue(str_starts_with($this->export($w['adm'], 'students', self::WINDOW . '&bom=1')->contents(), "\xEF\xBB\xBFanalytics_id,"), 'BOM on request, for Excel');
        $head = $w['adm']->call('HEAD', '/api/admin/export/students?' . self::WINDOW);
        $this->assertSame(200, $head->status);
        $this->assertSame('', $head->contents(), 'HEAD sends no body');
    }

    public function testEveryDatasetSendsANonEmptyBodyWithItsExactLength(): void
    {
        $w = $this->world();
        foreach (array_keys(DatasetExporter::COLUMNS) as $dataset) {
            foreach (['csv', 'json'] as $format) {
                $r = $this->export($w['adm'], $dataset, self::WINDOW . "&format=$format");
                $this->assertSame(200, $r->status, "$dataset $format: " . $r->body);
                $body = $r->contents();
                $this->assertTrue($body !== '', "$dataset $format is empty");
                $this->assertSame((string) strlen($body), $r->headers['Content-Length'] ?? null, "$dataset $format length");
                $this->assertSame($body, $r->contents(), "$dataset $format can be read twice");
                $this->assertSame('identity', $r->headers['Content-Encoding']);
            }
        }
    }

    public function testExportsAreRateLimitedPerAdministrator(): void
    {
        $this->boot(['rate_limit_enabled' => true]);
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        for ($i = 1; $i <= 10; $i++) { $this->assertSame(200, $this->export($adm, 'students')->status, "export $i"); }
        $r = $this->export($adm, 'students');
        $this->assertSame(429, $r->status, 'the 11th export within an hour is refused');
        $this->assertTrue(isset($r->headers['Retry-After']));
    }

    public function testTheWeeklyDatasetUsesRelativeWeeksFreshKeysAndSuppressesSmallGroups(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $students = [];
        for ($i = 1; $i <= 5; $i++) { $students[] = $this->student("w$i@example.test", "Week Student$i"); }
        foreach (array_slice($students, 0, 4) as $s) { $this->takeQuiz($s, $quiz, true); }
        $this->assertSame(1, count($this->csv($this->export($adm, 'student_weekly'))), 'four students in week 0: suppressed, header only');
        $this->takeQuiz($students[4], $quiz, false);
        $rows = array_slice($this->csv($this->export($adm, 'student_weekly')), 1);
        $this->assertSame(5, count($rows), 'five students share week 0');
        $this->assertSame(['0'], array_values(array_unique(array_column($rows, 1))));
        $again = array_slice($this->csv($this->export($adm, 'student_weekly')), 1);
        $this->assertSame([], array_values(array_intersect(array_column($rows, 0), array_column($again, 0))), 'the keys are new in every export');
        $body = $this->export($adm, 'student_weekly')->contents();
        $this->assertNotContains('2026-', $body, 'no calendar date');
        foreach ($this->db->all('SELECT analytics_id FROM users') as $u) { $this->assertNotContains($u['analytics_id'], $body); }
    }

    public function testTheWeeklyThresholdIsFiveUnlessAnAdminChangesItAndTheNumberIsAudited(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $a = $this->student('w1@example.test', 'Week Student1'); $this->takeQuiz($a, $quiz, true);
        $this->takeQuiz($this->student('w2@example.test', 'Week Student2'), $quiz, true);

        $this->assertSame(5, AryaHub\Modules\Analytics\DatasetExporter::K_ANONYMITY);
        $this->assertSame(1, count($this->csv($this->export($adm, 'student_weekly'))), 'the default hides a week with two students');
        $this->assertSame(3, count($this->csv($this->export($adm, 'student_weekly', self::WINDOW . '&minStudents=2'))));
        $this->assertSame(1, count($this->csv($this->export($adm, 'student_weekly', self::WINDOW . '&minStudents=3'))));
        $this->assertSame(3, count($this->csv($this->export($adm, 'student_weekly', self::WINDOW . '&minStudents=1'))));
        foreach (['0', '-1', '1001', 'x'] as $bad) { $this->assertSame(400, $this->export($adm, 'student_weekly', self::WINDOW . "&minStudents=$bad")->status, $bad); }
        $this->assertSame(400, $this->export($adm, 'students', self::WINDOW . '&minStudents=2')->status, 'only the weekly dataset takes it');
        $this->assertSame(403, $this->export($a, 'student_weekly', self::WINDOW . '&minStudents=1')->status);

        $audited = array_map(static fn(array $x): int => json_decode($x['metadata'], true)['minStudents'],
            $this->db->all("SELECT metadata FROM audit_log WHERE action = 'dataset.exported' ORDER BY created_at, id"));
        sort($audited);
        $this->assertSame([1, 2, 3, 5], $audited);
    }
}
