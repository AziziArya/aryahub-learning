<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Clock;

/** End to end: admin authors -> student takes -> server scores. */
final class QuizEngineTest extends ApiTestCase
{
    /** @return array<string, mixed> */
    private function start(Client $s, string $quizId, int $status = 201): array { return $this->json($s->post("/api/quizzes/$quizId/attempts"), $status)['attempt'] ?? []; }

    /** @param array<string, mixed> $attempt */
    private function q(array $attempt, string $promptStart): array
    {
        foreach ($attempt['questions'] as $q) { if (str_starts_with($q['prompt'], $promptStart)) { return $q; } }
        $this->fail("no question starting with '$promptStart'");
    }

    private function opt(array $q, string $text): string
    {
        foreach ($q['options'] as $o) { if ($o['text'] === $text) { return $o['id']; } }
        $this->fail("no option '$text'");
    }

    /** Answers every question correctly (or wrongly) in the sample quiz. */
    private function answerSample(Client $s, array $attempt, bool $correct = true): void
    {
        $id = $attempt['attemptId'];
        $put = fn(array $q, array $a) => $this->assertSame(200, $s->put("/api/attempts/$id/answers/{$q['id']}", ['answer' => $a])->status);
        $q1 = $this->q($attempt, 'Which layer'); $q2 = $this->q($attempt, 'Pick'); $q3 = $this->q($attempt, 'TCP'); $q4 = $this->q($attempt, 'Default');
        $put($q1, ['optionIds' => [$this->opt($q1, $correct ? 'Network' : 'Physical')]]);
        $put($q2, ['optionIds' => $correct ? [$this->opt($q2, '10.0.0.0/8'), $this->opt($q2, '192.168.0.0/16')] : [$this->opt($q2, '8.8.8.0/24')]]);
        $put($q3, ['optionIds' => [$this->opt($q3, $correct ? 'False' : 'True')]]);
        $put($q4, ['text' => $correct ? ' 443 ' : '80']);
    }

    public function testTheFullStudentJourney(): void
    {
        $adm = $this->admin(); $stu = $this->student('s@example.test');
        $quizId = $this->publishQuiz($adm);

        $list = $this->json($stu->get('/api/quizzes'))['quizzes'];
        $this->assertSame(1, count($list));
        $this->assertSame([4, 'official', null], [$list[0]['questionCount'], $list[0]['type'], $list[0]['openAttemptId']]);

        $attempt = $this->start($stu, $quizId);
        $this->assertSame('in_progress', $attempt['status']);
        $this->assertSame(4, count($attempt['questions']));
        $this->assertSame([], $attempt['answers']);
        $this->answerSample($stu, $attempt);

        $res = $this->json($stu->post("/api/attempts/{$attempt['attemptId']}/submit"))['result'];
        $this->assertSame([5.0, 5.0, 100.0, 4, 0, 0], [$res['score'], $res['maxScore'], $res['percentage'], $res['correct'], $res['incorrect'], $res['unanswered']]);
        $this->assertSame(5, array_sum(array_column($res['questions'], 'pointsEarned')) - 0, 'q1 is worth 2 points, the others 1 each');
        $this->assertSame(['correct', 'correct', 'correct', 'correct'], array_column($res['questions'], 'status'));
        $this->assertSame('Layer 3 is the network layer.', $res['questions'][0]['explanation']);

        $hist = $this->json($stu->get("/api/quizzes/$quizId/attempts"))['attempts'];
        $this->assertSame(['submitted', 100.0], [$hist[0]['status'], $hist[0]['percentage']]);
        $list = $this->json($stu->get('/api/quizzes'))['quizzes'];
        $this->assertSame([1, 100.0], [$list[0]['myAttempts'], $list[0]['myBestPercentage']]);
        $this->assertSame($res['percentage'], $this->json($stu->get("/api/attempts/{$attempt['attemptId']}/result"))['result']['percentage']);
    }

    public function testWrongAnswersAndUnansweredAreScoredByTheServer(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['passing_percentage' => 50]));
        $a = $this->start($stu, $quizId);
        $this->answerSample($stu, $a, false);
        $res = $this->json($stu->post("/api/attempts/{$a['attemptId']}/submit"))['result'];
        $this->assertSame([0.0, 0.0, 4, false], [$res['score'], $res['percentage'], $res['incorrect'], $res['passed']]);

        $b = $this->start($stu, $quizId);
        $this->assertSame(200, $stu->put("/api/attempts/{$b['attemptId']}/answers/{$this->q($b, 'TCP')['id']}", ['answer' => ['optionIds' => [$this->opt($this->q($b, 'TCP'), 'False')]]])->status);
        $res2 = $this->json($stu->post("/api/attempts/{$b['attemptId']}/submit"))['result'];
        $this->assertSame([1, 0, 3, 20.0, false], [$res2['correct'], $res2['incorrect'], $res2['unanswered'], $res2['percentage'], $res2['passed']]);
    }

    public function testStudentPayloadsNeverContainTheAnswerKey(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $detail = $stu->get("/api/quizzes/$quizId")->body;
        $attempt = $stu->post("/api/quizzes/$quizId/attempts");
        foreach ([$detail, $attempt->body] as $body) {
            foreach (['is_correct', '"correct"', 'correct_answer', 'accepted_answers', 'acceptedAnswers', 'explanation', 'Layer 3 is the network layer'] as $leak) { $this->assertNotContains($leak, $body, "must not leak $leak before submission"); }
        }
        $q4 = $this->q($this->json($attempt, 201)['attempt'], 'Default');
        $this->assertSame([], $q4['options'], 'short-answer accepted answers are never sent');
        $this->assertNotContains('"443"', json_encode($this->json($attempt, 201)['attempt']['questions']));   // quoted: a bare 443 can occur inside a random hex UUID
    }

    public function testStartingTwiceResumesTheSameAttemptWithSavedAnswers(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $a = $this->start($stu, $quizId);
        $q3 = $this->q($a, 'TCP');
        $stu->put("/api/attempts/{$a['attemptId']}/answers/{$q3['id']}", ['answer' => ['optionIds' => [$this->opt($q3, 'False')]]]);
        $again = $this->start($stu, $quizId);
        $this->assertSame($a['attemptId'], $again['attemptId']);
        $this->assertSame([$this->opt($q3, 'False')], $again['answers'][$q3['id']]['optionIds']);
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_attempts'));
        $this->assertSame($a['attemptId'], $this->json($stu->get('/api/quizzes'))['quizzes'][0]['openAttemptId']);
        $stu->put("/api/attempts/{$a['attemptId']}/answers/{$q3['id']}", ['answer' => null]);
        $this->assertSame([], $this->start($stu, $quizId)['answers'], 'a null answer clears it');
    }

    public function testClientCannotInjectScoresOrForeignOptions(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $a = $this->start($stu, $quizId); $id = $a['attemptId'];
        $q1 = $this->q($a, 'Which layer'); $q2 = $this->q($a, 'Pick');
        $this->assertSame(400, $stu->post("/api/attempts/$id/submit", ['score' => 100, 'percentage' => 100])->status, 'unknown fields rejected');
        $this->assertSame(400, $stu->put("/api/attempts/$id/answers/{$q1['id']}", ['answer' => ['optionIds' => [$this->opt($q1, 'Network')], 'correct' => true]])->status);
        $this->assertSame(422, $stu->put("/api/attempts/$id/answers/{$q1['id']}", ['answer' => ['optionIds' => [$this->opt($q2, '10.0.0.0/8')]]])->status, 'an option from another question');
        $this->assertSame(400, $stu->put("/api/attempts/$id/answers/{$q1['id']}", ['answer' => ['optionIds' => [$this->opt($q1, 'Network'), $this->opt($q1, 'Physical')]]])->status, 'single choice takes exactly one');
        $this->assertSame(404, $stu->put("/api/attempts/$id/answers/00000000-0000-4000-8000-000000000000", ['answer' => ['text' => 'x']])->status);
        $this->assertSame(400, $stu->put("/api/attempts/$id/answers/{$q1['id']}", ['answer' => ['optionIds' => [$this->opt($q1, 'Network')]], 'isCorrect' => true])->status);
        $res = $this->json($stu->post("/api/attempts/$id/submit"))['result'];
        $this->assertSame(0.0, $res['percentage'], 'nothing legitimate was saved');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_answers WHERE attempt_id = ? AND is_correct = 1', [$id]));
    }

    public function testSubmitIsIdempotentAndClosesTheAttempt(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $a = $this->start($stu, $quizId); $id = $a['attemptId'];
        $this->answerSample($stu, $a);
        $first = $this->json($stu->post("/api/attempts/$id/submit"))['result'];
        $second = $this->json($stu->post("/api/attempts/$id/submit"))['result'];
        $this->assertSame($first, $second, 'a retried submit returns the same result');
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'quiz_submitted'"), 'one event, not two');
        $q1 = $this->q($a, 'Which layer');
        $this->assertSame('ATTEMPT_CLOSED', $this->json($stu->put("/api/attempts/$id/answers/{$q1['id']}", ['answer' => ['optionIds' => [$this->opt($q1, 'Physical')]]]), 409)['error']['code']);
        $this->assertSame(100.0, $this->json($stu->get("/api/attempts/$id/result"))['result']['percentage'], 'answers cannot change after submit');
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM quiz_attempts WHERE status = 'submitted'"));
        $this->assertSame('submitted', $this->json($stu->get("/api/attempts/$id"))['attempt']['status'], 'GET on a finished attempt returns its result');
    }

    public function testSubmitCanCarryAllAnswersInOneRequest(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $a = $this->start($stu, $quizId);
        $batch = [$this->q($a, 'Which layer')['id'] => ['optionIds' => [$this->opt($this->q($a, 'Which layer'), 'Network')]], $this->q($a, 'Default')['id'] => ['text' => '443']];
        $res = $this->json($stu->post("/api/attempts/{$a['attemptId']}/submit", ['answers' => $batch]))['result'];
        $this->assertSame([2, 0, 2], [$res['correct'], $res['incorrect'], $res['unanswered']]);
        $this->assertSame(3.0 / 5.0 * 100, $res['percentage']);
    }

    public function testAttemptsBelongToTheirOwnerOnly(): void
    {
        $adm = $this->admin(); $alice = $this->student('alice@example.test'); $bob = $this->student('bob@example.test');
        $quizId = $this->publishQuiz($adm);
        $a = $this->start($alice, $quizId); $id = $a['attemptId']; $q1 = $this->q($a, 'Which layer');
        $this->answerSample($alice, $a);
        $this->assertSame(404, $bob->get("/api/attempts/$id")->status);
        $this->assertSame(404, $bob->put("/api/attempts/$id/answers/{$q1['id']}", ['answer' => ['optionIds' => [$this->opt($q1, 'Physical')]]])->status);
        $this->assertSame(404, $bob->post("/api/attempts/$id/submit")->status);
        $this->assertSame(404, $bob->post("/api/attempts/$id/abandon")->status);
        $alice->post("/api/attempts/$id/submit");
        $this->assertSame(404, $bob->get("/api/attempts/$id/result")->status);
        $this->assertSame(404, $adm->get("/api/attempts/$id/result")->status, 'even admins read results through the owner only');
        $this->assertSame(404, $bob->get('/api/attempts/not-a-uuid')->status);
        $this->assertSame(0, count($this->json($bob->get("/api/quizzes/$quizId/attempts"))['attempts']));
    }

    public function testAttemptLimitCountsFinishedAndAbandonedAttempts(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['max_attempts' => 2]));
        $this->assertSame(2, $this->json($stu->get("/api/quizzes/$quizId"))['quiz']['attemptsRemaining']);
        $a = $this->start($stu, $quizId); $stu->post("/api/attempts/{$a['attemptId']}/submit");
        $b = $this->start($stu, $quizId); $this->assertSame(204, $stu->post("/api/attempts/{$b['attemptId']}/abandon")->status);
        $this->assertSame('ATTEMPT_LIMIT', $this->json($stu->post("/api/quizzes/$quizId/attempts"), 409)['error']['code']);
        $this->assertSame(0, $this->json($stu->get("/api/quizzes/$quizId"))['quiz']['attemptsRemaining']);
        $this->assertSame('ATTEMPT_CLOSED', $this->json($stu->post("/api/attempts/{$b['attemptId']}/submit"), 409)['error']['code'], 'an abandoned attempt cannot be submitted');
        $other = $this->student();
        $this->assertSame(201, $other->post("/api/quizzes/$quizId/attempts")->status, 'limits are per student');
    }

    public function testTheTimerIsEnforcedOnTheServer(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['time_limit_seconds' => 60]));
        Clock::freeze(new DateTimeImmutable('2026-05-01 10:00:00', new DateTimeZone('UTC')));
        $a = $this->start($stu, $quizId); $id = $a['attemptId'];
        $this->assertSame(60, $a['remainingSeconds']);
        $q3 = $this->q($a, 'TCP'); $q1 = $this->q($a, 'Which layer');
        Clock::advance('+30 seconds');
        $this->assertSame(200, $stu->put("/api/attempts/$id/answers/{$q3['id']}", ['answer' => ['optionIds' => [$this->opt($q3, 'False')]]])->status);
        $this->assertSame(30, $this->json($stu->get("/api/attempts/$id"))['attempt']['remainingSeconds']);
        Clock::advance('+34 seconds');   // 64s: inside the 5s grace
        $this->assertSame(200, $stu->put("/api/attempts/$id/answers/{$q1['id']}", ['answer' => ['optionIds' => [$this->opt($q1, 'Network')]]])->status, 'network grace');
        Clock::advance('+10 seconds');   // 74s: past the grace
        $this->assertSame('TIME_EXPIRED', $this->json($stu->put("/api/attempts/$id/answers/{$this->q($a, 'Default')['id']}", ['answer' => ['text' => '443']]), 409)['error']['code']);
        $res = $this->json($stu->get("/api/attempts/$id/result"))['result'];
        $this->assertSame([true, 60, 2, 0, 2], [$res['timedOut'], $res['durationSeconds'], $res['correct'], $res['incorrect'], $res['unanswered']], 'saved answers were scored; the late answer was not');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_answers WHERE attempt_id = ? AND question_id = ?', [$id, $this->q($a, 'Default')['id']]), 'the late answer was not stored');
    }

    public function testSubmittingAfterTheDeadlineIgnoresLateAnswers(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['time_limit_seconds' => 30]));
        Clock::freeze(new DateTimeImmutable('2026-05-01 10:00:00', new DateTimeZone('UTC')));
        $a = $this->start($stu, $quizId);
        Clock::advance('+2 minutes');
        $res = $this->json($stu->post("/api/attempts/{$a['attemptId']}/submit", ['answers' => [$this->q($a, 'Default')['id'] => ['text' => '443']]]))['result'];
        $this->assertSame([true, 0, 4], [$res['timedOut'], $res['correct'], $res['unanswered']]);
    }

    public function testAnExpiredOpenAttemptIsFinalisedWhenTheStudentReturns(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['time_limit_seconds' => 30, 'max_attempts' => 2]));
        Clock::freeze(new DateTimeImmutable('2026-05-01 10:00:00', new DateTimeZone('UTC')));
        $a = $this->start($stu, $quizId);
        Clock::advance('+1 hour');
        $this->assertSame('submitted', $this->json($stu->get("/api/attempts/{$a['attemptId']}"))['attempt']['status']);
        $b = $this->start($stu, $quizId);
        $this->assertTrue($b['attemptId'] !== $a['attemptId'], 'a fresh attempt starts after the old one timed out');
    }

    public function testCronSweepAutoSubmitsTimedOutAndClosesStaleAttempts(): void
    {
        $adm = $this->admin(); $timed = $this->student(); $stale = $this->student();
        $q1 = $this->publishQuiz($adm, $this->sampleQuiz(['time_limit_seconds' => 30]));
        $q2 = $this->publishQuiz($adm);
        Clock::freeze(new DateTimeImmutable('2026-05-01 10:00:00', new DateTimeZone('UTC')));
        $a = $this->start($timed, $q1); $b = $this->start($stale, $q2);
        Clock::advance('+3 days');
        $this->assertSame(['autoSubmitted' => 1, 'abandoned' => 1], $this->app['attempts']->sweep());
        $this->assertSame('submitted', $this->db->value('SELECT status FROM quiz_attempts WHERE id = ?', [$a['attemptId']]));
        $this->assertSame('abandoned', $this->db->value('SELECT status FROM quiz_attempts WHERE id = ?', [$b['attemptId']]));
    }

    public function testAnswersAreHiddenAfterSubmitWhenTheQuizSaysSo(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['show_answers_after_submit' => false]));
        $a = $this->start($stu, $quizId); $this->answerSample($stu, $a, false);
        $res = $this->json($stu->post("/api/attempts/{$a['attemptId']}/submit"))['result'];
        $this->assertFalse($res['answersRevealed']);
        $body = json_encode($res);
        foreach (['"correct":true', '"correct":false', 'explanation', 'acceptedAnswers', 'Layer 3'] as $leak) { $this->assertNotContains($leak, $body); }
        $this->assertSame(['incorrect', 'incorrect', 'incorrect', 'incorrect'], array_column($res['questions'], 'status'), 'status is still shown');
    }

    public function testShuffleIsStableAcrossResumeAndNeverBreaksScoring(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['shuffle_questions' => true, 'shuffle_options' => true]));
        $a = $this->start($stu, $quizId);
        $again = $this->start($stu, $quizId);
        $this->assertSame(array_column($a['questions'], 'id'), array_column($again['questions'], 'id'), 'same order after resume');
        $this->answerSample($stu, $a);
        $this->assertSame(100.0, $this->json($stu->post("/api/attempts/{$a['attemptId']}/submit"))['result']['percentage']);
        $q3 = $this->q($a, 'TCP');
        $this->assertSame(['True', 'False'], array_column($q3['options'], 'text'), 'true/false options keep their order');
    }

    public function testStudentsOnlySeePublishedQuizzes(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $draft = $this->json($adm->post('/api/admin/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->assertSame(0, count($this->json($stu->get('/api/quizzes'))['quizzes']));
        $this->assertSame(404, $stu->get("/api/quizzes/$draft")->status);
        $this->assertSame(404, $stu->post("/api/quizzes/$draft/attempts")->status);
        $adm->post("/api/admin/quizzes/$draft/publish");
        $this->assertSame(201, $stu->post("/api/quizzes/$draft/attempts")->status);
        $adm->post("/api/admin/quizzes/$draft/archive");
        $this->assertSame(404, $stu->get("/api/quizzes/$draft")->status, 'archived quizzes disappear');
        $this->assertSame(404, $stu->post("/api/quizzes/$draft/attempts")->status);
    }

    public function testPublishedVersionsAreImmutableAndOldAttemptsKeepTheirMeaning(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $old = $this->start($stu, $quizId); $this->answerSample($stu, $old);
        $oldResult = $this->json($stu->post("/api/attempts/{$old['attemptId']}/submit"))['result'];

        // Editing a published quiz starts version 2; version 1 is untouched.
        $v2 = $this->sampleQuiz(); $v2['title'] = 'Networking basics (revised)'; $v2['questions'][3]['accepted_answers'] = ['8443'];
        $r = $this->json($adm->put("/api/admin/quizzes/$quizId/draft", ['definition' => $v2]));
        $this->assertSame([2, true], [$r['versionNumber'], $r['createdNewVersion']]);
        $v1def = $this->json($adm->get("/api/admin/quizzes/$quizId/versions/1/export"));
        $this->assertSame(['443'], $v1def['questions'][3]['accepted_answers']);
        $this->assertSame(['Networking basics', true], [$this->json($stu->get("/api/quizzes/$quizId"))['quiz']['title'], $this->count("SELECT COUNT(*) FROM quiz_versions WHERE quiz_id = ? AND published_at IS NOT NULL", [$quizId]) === 1], 'students still see v1 until v2 is published');
        $adm->post("/api/admin/quizzes/$quizId/publish");

        $this->assertSame($oldResult['percentage'], $this->json($stu->get("/api/attempts/{$old['attemptId']}/result"))['result']['percentage'], 'history is unchanged by the new version');
        $this->assertSame(1, $this->json($stu->get("/api/attempts/{$old['attemptId']}/result"))['result']['versionNumber']);
        $new = $this->start($stu, $quizId);
        $this->answerSample($stu, $new);   // answers '443', which v2 no longer accepts
        $res = $this->json($stu->post("/api/attempts/{$new['attemptId']}/submit"))['result'];
        $this->assertSame([2, 3, 1], [$res['versionNumber'], $res['correct'], $res['incorrect']]);
    }

    public function testNothingCanWriteToAPublishedVersionNotEvenCode(): void
    {
        $adm = $this->admin();
        $quizId = $this->publishQuiz($adm);
        $vid = (string) $this->db->value('SELECT id FROM quiz_versions WHERE quiz_id = ?', [$quizId]);
        $e = $this->assertThrows(AryaHub\Http\HttpException::class, fn() => $this->app['quizzes']->assertDraft($vid));
        $this->assertSame('VERSION_PUBLISHED', $e->errorCode);
        if ($this->db->value("SELECT status FROM schema_features WHERE name = 'integrity_triggers'") === 'enabled') {
            $this->assertThrows(AryaHub\Database\DatabaseException::class, fn() => $this->db->exec("UPDATE question_options SET is_correct = 1 WHERE question_id = (SELECT id FROM questions WHERE quiz_version_id = ? LIMIT 1)", [$vid]), 'immutable');
        }
        $this->assertSame('ALREADY_PUBLISHED', $this->json($adm->post("/api/admin/quizzes/$quizId/publish", ['versionNumber' => 1]), 409)['error']['code']);
    }

    public function testDraftsAreEditedInPlaceAndValidatedOnPublish(): void
    {
        $adm = $this->admin();
        $id = $this->json($adm->post('/api/admin/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $d2 = $this->sampleQuiz(); $d2['questions'] = array_slice($d2['questions'], 0, 2);
        $this->assertSame([1, false], array_values($this->json($adm->put("/api/admin/quizzes/$id/draft", ['definition' => $d2]))));
        $this->assertSame(2, count($this->json($adm->get("/api/admin/quizzes/$id/versions/1/export"))['questions']));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_versions WHERE quiz_id = ?', [$id]), 'no new version while still a draft');
        $bad = $this->sampleQuiz(); $bad['questions'][0]['options'][0]['correct'] = true;
        $r = $this->json($adm->put("/api/admin/quizzes/$id/draft", ['definition' => $bad]), 400);
        $this->assertSame('questions[0].options', $r['error']['details'][0]['field']);
        $this->assertSame(2, count($this->json($adm->get("/api/admin/quizzes/$id/versions/1/export"))['questions']), 'a rejected draft changes nothing');
    }

    public function testValidationReportAndPreviewDoNotSave(): void
    {
        $adm = $this->admin();
        $bad = $this->sampleQuiz(); $bad['questions'][1]['type'] = 'essay'; $bad['extra'] = 1;
        $rep = $this->json($adm->post('/api/admin/quizzes/validate', ['definition' => $bad]));
        $this->assertFalse($rep['valid']);
        $this->assertSame(['extra', 'questions[1].type'], array_column($rep['issues'], 'path'));
        $ok = $this->json($adm->post('/api/admin/quizzes/validate', ['definition' => $this->sampleQuiz()]));
        $this->assertTrue($ok['valid']);
        $this->assertSame('q1', $ok['normalized']['questions'][0]['id']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quizzes'), 'validation never saves');

        $id = $this->json($adm->post('/api/admin/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $pv = $this->json($adm->get("/api/admin/quizzes/$id/versions/1/preview"))['preview'];
        $this->assertSame([4, false], [count($pv['questions']), $pv['published']]);
        $this->assertNotContains('is_correct', json_encode($pv));
    }

    public function testExportThenImportRoundTrips(): void
    {
        $adm = $this->admin();
        $id = $this->publishQuiz($adm);
        $export = $this->json($adm->get("/api/admin/quizzes/$id/versions/1/export"));
        $this->assertSame([], \AryaHub\Modules\Quiz\QuizSchema::validate($export), 'an export is a valid import');
        $copy = $this->json($adm->post('/api/admin/quizzes', ['definition' => $export]), 201)['quizId'];
        $this->assertSame($export, $this->json($adm->get("/api/admin/quizzes/$copy/versions/1/export")), 'import -> export is lossless');
        $this->assertSame(\AryaHub\Modules\Quiz\QuizSchema::normalize($this->sampleQuiz()), $export);
    }

    public function testQuizAdministrationIsAdminOnly(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $id = $this->publishQuiz($adm);
        foreach ([['GET', '/api/admin/quizzes'], ['POST', '/api/admin/quizzes/validate'], ['GET', "/api/admin/quizzes/$id"], ['GET', "/api/admin/quizzes/$id/versions/1/export"], ['GET', "/api/admin/quizzes/$id/versions/1/preview"], ['PUT', "/api/admin/quizzes/$id/draft"], ['POST', "/api/admin/quizzes/$id/publish"], ['POST', "/api/admin/quizzes/$id/archive"]] as [$m, $p]) {
            $this->assertSame(403, $stu->call($m, $p, $m === 'GET' ? null : ['definition' => $this->sampleQuiz()])->status, "$m $p must be admin only");
            $this->assertSame(401, $this->client()->call($m, $p, $m === 'GET' ? null : [])->status);
        }
        $this->assertSame(1, count($this->json($adm->get('/api/admin/quizzes?status=published'))['quizzes']));
    }

    public function testQuestionLevelAndLifecycleEventsAreRecordedOnce(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $a = $this->start($stu, $quizId); $this->start($stu, $quizId);   // resume must not double count
        $this->answerSample($stu, $a); $this->answerSample($stu, $a);      // re-saving must not double count
        $stu->post("/api/attempts/{$a['attemptId']}/submit"); $stu->post("/api/attempts/{$a['attemptId']}/submit");
        $stu->get("/api/attempts/{$a['attemptId']}/result"); $stu->get("/api/attempts/{$a['attemptId']}/result");
        $ev = fn(string $n) => $this->count('SELECT COUNT(*) FROM analytics_events WHERE event_name = ?', [$n]);
        $this->assertSame([1, 4, 1, 1], [$ev('quiz_started'), $ev('question_answered'), $ev('quiz_submitted'), $ev('quiz_reviewed')]);
        $meta = json_decode((string) $this->db->value("SELECT metadata FROM analytics_events WHERE event_name = 'quiz_submitted'"), true);
        $this->assertSame(100.0, (float) $meta['percentage']);
    }

    public function testListenersRunInsideTheSubmitTransaction(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm);
        $seen = [];
        $this->app['attempts']->onSubmitted(function (array $attempt, array $result, string $qid) use (&$seen): void { $seen[] = [$result['percentage'], $qid]; });
        $a = $this->start($stu, $quizId); $this->answerSample($stu, $a);
        $stu->post("/api/attempts/{$a['attemptId']}/submit"); $stu->post("/api/attempts/{$a['attemptId']}/submit");
        $this->assertSame([[100.0, $quizId]], $seen, 'exactly once, even when the client retries');
    }

    public function testIdsAndPathsAreValidated(): void
    {
        $stu = $this->student();
        $this->assertSame(400, $stu->get('/api/quizzes/not-a-uuid')->status);
        $this->assertSame(404, $stu->get('/api/quizzes/00000000-0000-4000-8000-000000000000')->status);
        $this->assertSame(400, $stu->get('/api/quizzes?type=hacked')->status);
        $adm = $this->admin();
        $this->assertSame(404, $adm->get('/api/admin/quizzes/' . $this->publishQuiz($adm) . '/versions/abc/export')->status);
    }

    /** The timer contract: on time up to deadline + grace INCLUSIVE (millisecond precision); anything later is timed out. */
    public function testTimedOutMeansTheDeadlinePlusGracePassedNotMerelyTheLimitReached(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $quizId = $this->publishQuiz($adm, $this->sampleQuiz(['time_limit_seconds' => 60]));
        $base = new DateTimeImmutable('2026-05-01 10:00:00.000', new DateTimeZone('UTC'));
        // [elapsed ms, timedOut, correct answers counted, duration seconds recorded]
        $cases = [[59_999, false, 1, 59], [60_000, false, 1, 60], [64_000, false, 1, 60], [65_000, false, 1, 60], [65_001, true, 0, 60], [66_000, true, 0, 60], [3_600_000, true, 0, 60]];
        foreach ($cases as [$ms, $timedOut, $correct, $duration]) {
            Clock::freeze($base);
            $a = $this->start($stu, $quizId);
            Clock::freeze($base->modify("+$ms milliseconds"));
            $res = $this->json($stu->post("/api/attempts/{$a['attemptId']}/submit", ['answers' => [$this->q($a, 'Default')['id'] => ['text' => '443']]]))['result'];
            $this->assertSame([$timedOut, $correct, $duration], [$res['timedOut'], $res['correct'], $res['durationSeconds']], "submitted after {$ms}ms");
            $this->assertSame($timedOut ? 1 : 0, (int) $this->db->value('SELECT timed_out FROM quiz_attempts WHERE id = ?', [$a['attemptId']]), 'the reason is stored, not inferred');
            $again = $this->json($stu->get("/api/attempts/{$a['attemptId']}/result"))['result'];
            $this->assertSame($timedOut, $again['timedOut'], 'and it is stable on later reads');
        }
        $plain = $this->publishQuiz($adm);
        Clock::freeze($base); $p = $this->start($stu, $plain); Clock::freeze($base->modify('+10 days'));
        $this->assertFalse($this->json($stu->post("/api/attempts/{$p['attemptId']}/submit"))['result']['timedOut'], 'an untimed quiz can never time out');
    }
}
