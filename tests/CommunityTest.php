<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Ids;

/** Student-created quizzes: ownership, review workflow, moderation, ratings, reports, creator rewards. */
final class CommunityTest extends ApiTestCase
{
    private function mk(Client $c, ?array $def = null): string { return $this->json($c->post('/api/my/quizzes', ['definition' => $def ?? $this->sampleQuiz()]), 201)['quizId']; }

    private function submit(Client $c, string $id): array { return $this->json($c->post("/api/my/quizzes/$id/submit-for-review")); }

    private function approve(Client $adm, string $id): array { return $this->json($adm->post("/api/admin/moderation/quizzes/$id/approve", [])); }

    /** creator + published community quiz */
    private function live(Client $adm, Client $creator, ?array $def = null): string { $id = $this->mk($creator, $def); $this->submit($creator, $id); $this->approve($adm, $id); return $id; }

    private function listed(Client $c): array { return array_column($this->json($c->get('/api/quizzes?type=community'))['quizzes'], null, 'id'); }

    public function testTheFullWorkflowFromDraftToPublishedWithAttribution(): void
    {
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $other = $this->student('o@example.test');
        $id = $this->mk($cr);
        $mine = $this->json($cr->get('/api/my/quizzes'))['quizzes'][0];
        $this->assertSame([$id, 'draft', false], [$mine['id'], $mine['status'], $mine['canEdit'] === false]);
        $this->assertSame([404, []], [$other->get("/api/quizzes/$id")->status, array_keys($this->listed($other))], 'a draft is invisible to everyone else');
        $this->assertSame('pending_review', $this->submit($cr, $id)['quiz']['status']);
        $this->assertSame('IN_REVIEW', $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $this->sampleQuiz()]), 409)['error']['code'], 'no edits while a moderator reads it');
        $this->assertSame(404, $other->get("/api/quizzes/$id")->status, 'pending content is still not public');
        $q = $this->json($adm->get('/api/admin/moderation/queue'))['queue'];
        $this->assertSame([[$id, 1, false, 4, 'Creator']], array_map(fn($x) => [$x['quizId'], $x['versionNumber'], $x['isRevision'], $x['questionCount'], $x['creator']['displayName']], $q));

        $this->assertSame(['published', 1], array_values(array_intersect_key($this->approve($adm, $id), ['status' => 1, 'versionNumber' => 1])));
        $l = $this->listed($other)[$id];
        $this->assertSame(['community', 'Creator', 0], [$l['type'], $l['creator']['displayName'], $l['rating']['count']], 'community content is labelled and attributed');
        $official = $this->publishQuiz($adm);
        $officialList = $this->json($other->get('/api/quizzes'))['quizzes'];
        $officialRow = array_values(array_filter($officialList, static fn(array $q): bool => $q['id'] === $official))[0] ?? null;
        $this->assertTrue($officialRow !== null);
        $this->assertSame('official', $officialRow['type']);
        $this->assertTrue(!array_key_exists('creator', $officialRow));
        $this->assertSame([[], 20], [$this->json($adm->get('/api/admin/moderation/queue'))['queue'], $this->xpOf('cr@example.test')], 'queue empties and the creator earns the approval reward');
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'community_quiz_published'"));
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'community_quiz_created'"));
        $badge = array_column($this->json($cr->get('/api/gamification/badges'))['badges'], 'earned', 'code');
        $this->assertTrue($badge['first_creation']);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'quiz.approved'", [$id]));
        $this->assertSame(409, $adm->post("/api/admin/moderation/quizzes/$id/approve", [])->status, 'nothing left to approve');
    }

    public function testOnlyTheOwnerCanTouchADraftAndEveryoneElseSeesNothing(): void
    {
        $adm = $this->admin(); $cr = $this->student('cr@example.test'); $bob = $this->student('bob@example.test'); $anon = $this->client();
        $id = $this->mk($cr);
        foreach ([['GET', "/api/my/quizzes/$id"], ['PUT', "/api/my/quizzes/$id/draft"], ['GET', "/api/my/quizzes/$id/versions/1/export"], ['GET', "/api/my/quizzes/$id/versions/1/preview"],
                  ['POST', "/api/my/quizzes/$id/submit-for-review"], ['POST', "/api/my/quizzes/$id/withdraw"], ['POST', "/api/my/quizzes/$id/archive"]] as [$m, $p]) {
            $body = $m === 'PUT' ? ['definition' => $this->sampleQuiz()] : null;
            $this->assertSame(404, $bob->call($m, $p, $body)->status, "student $m $p");
            $this->assertSame(404, $adm->call($m, $p, $body)->status, "even an admin uses the admin routes, not /my: $m $p");
            $this->assertSame(401, $anon->call($m, $p, $body)->status);
        }
        $this->assertSame([], $this->json($bob->get('/api/my/quizzes'))['quizzes']);
        $this->assertSame(200, $cr->get("/api/my/quizzes/$id")->status);
        $this->assertSame(1, count($this->json($adm->get('/api/admin/quizzes?type=community'))['quizzes']), 'admins can still see it through admin tools');
        $official = $this->publishQuiz($adm);
        $this->assertSame(404, $cr->get("/api/my/quizzes/$official")->status, 'official quizzes are not "mine"');
        $this->assertSame(403, $cr->post("/api/admin/quizzes/$id/publish")->status, 'a student cannot publish through the admin API');
    }

    public function testPreviewHidesTheKeyWhileTheOwnersExportKeepsIt(): void
    {
        $cr = $this->student('cr@example.test'); $id = $this->mk($cr);
        $pv = $cr->get("/api/my/quizzes/$id/versions/1/preview")->body;
        foreach (['is_correct', '"correct"', 'correct_answer', 'accepted_answers', '"443"', 'Layer 3'] as $leak) { $this->assertNotContains($leak, $pv, "preview must not show $leak"); }
        $ex = $this->json($cr->get("/api/my/quizzes/$id/versions/1/export"));
        $this->assertSame(['443'], $ex['questions'][3]['accepted_answers']);
        $this->assertSame([], \AryaHub\Modules\Quiz\QuizSchema::validate($ex), 'an export is re-importable');
        $this->assertSame(404, $cr->get("/api/my/quizzes/$id/versions/9/preview")->status);
        $v = $this->json($cr->post('/api/my/quizzes/validate', ['definition' => ['title' => 'x']]));
        $this->assertFalse($v['valid']);
        $this->assertSame(0, count($this->json($cr->get('/api/my/quizzes'))['quizzes']) - 1, 'validate saved nothing');
    }

    public function testSpamAndLowQualityAreStoppedBeforeReview(): void
    {
        $this->boot(['community' => ['max_active_quizzes' => 2, 'max_pending' => 1]]);
        $adm = $this->admin(); $cr = $this->student('cr@example.test');
        $small = $this->sampleQuiz(); $small['questions'] = array_slice($small['questions'], 0, 2);
        $idSmall = $this->mk($cr, $small);
        $r = $this->json($cr->post("/api/my/quizzes/$idSmall/submit-for-review"), 400);
        $this->assertSame('questions', $r['error']['details'][0]['field'], 'fewer than 3 questions cannot be submitted');
        $this->assertSame(400, $cr->post('/api/my/quizzes', ['definition' => ['title' => 'x', 'questions' => []]])->status);
        $this->assertSame(400, $cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz(), 'createdBy' => 'x'])->status);
        $good = $this->mk($cr);
        $this->assertSame('TOO_MANY_QUIZZES', $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 409)['error']['code']);
        $this->submit($cr, $good);
        $this->assertSame('ALREADY_PENDING', $this->json($cr->post("/api/my/quizzes/$good/submit-for-review"), 409)['error']['code']);
        $this->assertSame('TOO_MANY_PENDING', $this->json($cr->post("/api/my/quizzes/$idSmall/submit-for-review"), 409)['error']['code']);
    }

    // ---------------------------------------------------------------------------------------------
    // B1: workflow, moderation, ratings, reports, creator card, metrics, rewards.
    // ---------------------------------------------------------------------------------------------

    /** Answers only the true/false question and submits (1 of 4 questions answered). @return array<string, mixed> the result */
    private function partial(Client $s, string $quizId): array
    {
        $a = $this->json($s->post("/api/quizzes/$quizId/attempts"), 201)['attempt'];
        foreach ($a['questions'] as $q) {
            if (!str_starts_with($q['prompt'], 'TCP')) { continue; }
            $opt = null;
            foreach ($q['options'] as $o) { if ($o['text'] === 'False') { $opt = $o['id']; } }
            $this->assertSame(200, $s->put("/api/attempts/{$a['attemptId']}/answers/{$q['id']}", ['answer' => ['optionIds' => [$opt]]])->status);
        }
        return $this->json($s->post("/api/attempts/{$a['attemptId']}/submit"))['result'];
    }

    /** The creator's own view of one quiz. @return array<string, mixed> */
    private function quizRow(Client $c, string $id): array { return $this->json($c->get("/api/my/quizzes/$id"))['quiz']; }

    private function title(Client $c, string $id): string { return $this->json($c->get("/api/quizzes/$id"))['quiz']['title']; }

    private function queueIds(Client $adm): array { return array_column($this->json($adm->get('/api/admin/moderation/queue'))['queue'], 'quizId'); }

    public function testARevisionKeepsTheLiveVersionServingUntilApproved(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $s1 = $this->student('s1@example.test'); $s2 = $this->student('s2@example.test');
        $id = $this->live($adm, $cr);
        $this->assertSame('NOTHING_TO_SUBMIT', $this->json($cr->post("/api/my/quizzes/$id/submit-for-review"), 409)['error']['code'], 'a published version without a new draft cannot be resubmitted');
        $old = $this->takeQuiz($s1, $id);
        $this->assertSame(1, $old['versionNumber']);

        $v2 = $this->sampleQuiz(); $v2['title'] = 'Networking basics v2';
        $saved = $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $v2]));
        $this->assertSame([2, true], [$saved['versionNumber'], $saved['createdNewVersion']], 'editing a published quiz starts version 2');
        $q = $this->quizRow($cr, $id);
        $this->assertSame(['published', 2, 1, null, true], [$q['status'], $q['latestVersion'], $q['liveVersion'], $q['pendingReviewVersion'], $q['canEdit']]);
        $this->assertSame('Networking basics', $this->title($s1, $id), 'students still see the live version while a draft revision exists');

        $pending = $this->submit($cr, $id)['quiz'];
        $this->assertSame(['published', 2, 1, false], [$pending['status'], $pending['pendingReviewVersion'], $pending['liveVersion'], $pending['canEdit']], 'a live quiz stays published while its revision waits');
        $this->assertSame('IN_REVIEW', $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $v2]), 409)['error']['code']);
        $queue = $this->json($adm->get('/api/admin/moderation/queue'))['queue'];
        $this->assertSame([[$id, 2, true]], array_map(fn($x) => [$x['quizId'], $x['versionNumber'], $x['isRevision']], $queue));
        $this->assertSame(1, $this->takeQuiz($s2, $id)['versionNumber'], 'new attempts still start on the live version');
        $this->assertSame('Networking basics', $this->title($s2, $id));

        $ap = $this->approve($adm, $id);
        $this->assertSame(['published', 2], [$ap['status'], $ap['versionNumber']]);
        $q = $this->quizRow($cr, $id);
        $this->assertSame([2, null, true], [$q['liveVersion'], $q['pendingReviewVersion'], $q['canEdit']]);
        $this->assertSame('Networking basics v2', $this->title($s1, $id));
        $this->assertSame(2, $this->takeQuiz($s1, $id)['versionNumber'], 'after approval new attempts use version 2');
        $this->assertSame(1, $this->json($s1->get("/api/attempts/{$old['attemptId']}/result"))['result']['versionNumber'], 'an old attempt keeps pointing at the version the student saw');
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM xp_events WHERE reason = 'creator_approved'"), 'approving a revision does not pay the approval reward again');
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'community_quiz_published'"), 'one publication event per approved version');
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'quiz.approved'", [$id]));
    }

    public function testARejectedRevisionLeavesTheLiveVersionUntouchedAndCanBeResubmitted(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $s = $this->student('s@example.test');
        $id = $this->live($adm, $cr);
        $v2 = $this->sampleQuiz(); $v2['title'] = 'Networking basics v2';
        $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $v2]));
        $this->submit($cr, $id);
        $rej = $this->json($adm->post("/api/admin/moderation/quizzes/$id/reject", ['note' => 'Question 2 is ambiguous']));
        $this->assertSame([$id, 'published'], [$rej['quizId'], $rej['status']], 'rejecting a revision does not unpublish the live quiz');
        $q = $this->quizRow($cr, $id);
        $this->assertSame(['published', 1, 2, null, 'Question 2 is ambiguous', true], [$q['status'], $q['liveVersion'], $q['latestVersion'], $q['pendingReviewVersion'], $q['reviewNote'], $q['canEdit']]);
        $this->assertTrue($q['reviewedAt'] !== null);
        $this->assertSame('Networking basics', $this->title($s, $id), 'students keep the live version');
        $this->assertSame([], $this->queueIds($adm));

        $again = $this->sampleQuiz(); $again['title'] = 'Networking basics v2b';
        $saved = $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $again]));
        $this->assertSame([2, false], [$saved['versionNumber'], $saved['createdNewVersion']], 'the rejected revision is edited in place');
        $this->assertNull($this->submit($cr, $id)['quiz']['reviewNote'], 'a new submission clears the old note');
        $this->approve($adm, $id);
        $this->assertSame('Networking basics v2b', $this->title($s, $id));
        $this->assertSame([1, 2], [$this->count("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'quiz.rejected'", [$id]), $this->count("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'quiz.approved'", [$id])]);
    }

    public function testRejectEditAndResubmitAFirstSubmission(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $other = $this->student('o@example.test');
        $id = $this->mk($cr); $this->submit($cr, $id);
        $this->assertSame(400, $adm->post("/api/admin/moderation/quizzes/$id/reject", [])->status, 'a rejection needs a note');
        $this->assertSame(400, $adm->post("/api/admin/moderation/quizzes/$id/reject", ['note' => 'ab'])->status);
        $this->assertSame(400, $adm->post("/api/admin/moderation/quizzes/$id/reject", ['note' => 'Fix the typos', 'x' => 1])->status);
        $this->assertSame(['rejected'], [$this->json($adm->post("/api/admin/moderation/quizzes/$id/reject", ['note' => 'Fix the typos']))['status']]);
        $q = $this->quizRow($cr, $id);
        $this->assertSame(['rejected', 'Fix the typos', null, true], [$q['status'], $q['reviewNote'], $q['pendingReviewVersion'], $q['canEdit']]);
        $this->assertTrue($q['reviewedAt'] !== null);
        $this->assertSame(404, $other->get("/api/quizzes/$id")->status, 'a rejected quiz is not public');
        $this->assertSame([], $this->queueIds($adm));
        $this->assertSame(0, $this->xpOf('cr@example.test'), 'a rejection pays nothing');
        foreach (['approve' => [], 'reject' => ['note' => 'again please']] as $act => $body) {
            $this->assertSame('NOTHING_PENDING', $this->json($adm->post("/api/admin/moderation/quizzes/$id/$act", $body), 409)['error']['code'], $act);
        }

        $fixed = $this->sampleQuiz(); $fixed['title'] = 'Fixed title';
        $saved = $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $fixed]));
        $this->assertSame([1, false], [$saved['versionNumber'], $saved['createdNewVersion']]);
        $re = $this->submit($cr, $id)['quiz'];
        $this->assertSame(['pending_review', null], [$re['status'], $re['reviewNote']]);
        $this->approve($adm, $id);
        $this->assertSame('Fixed title', $this->title($other, $id));
        $this->assertSame(20, $this->xpOf('cr@example.test'), 'the approval reward is paid once');
        $this->assertSame([1, 1, 1], [$this->count("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'quiz.rejected'", [$id]), $this->count("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'quiz.approved'", [$id]),
            $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'community_quiz_published'")]);
    }

    public function testWithdrawReturnsAFirstSubmissionToDraftAndKeepsALiveVersion(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $s = $this->student('s@example.test');
        $id = $this->mk($cr); $this->submit($cr, $id);
        $this->assertSame('pending_review', $this->quizRow($cr, $id)['status']);
        $this->assertSame(204, $cr->post("/api/my/quizzes/$id/withdraw")->status);
        $q = $this->quizRow($cr, $id);
        $this->assertSame(['draft', null, true], [$q['status'], $q['pendingReviewVersion'], $q['canEdit']]);
        $this->assertSame([], $this->queueIds($adm));
        $this->assertSame('NOT_PENDING', $this->json($cr->post("/api/my/quizzes/$id/withdraw"), 409)['error']['code']);
        $this->assertSame(409, $adm->post("/api/admin/moderation/quizzes/$id/approve", [])->status, 'a withdrawn quiz cannot be approved');

        $live = $this->live($adm, $cr);
        $v2 = $this->sampleQuiz(); $v2['title'] = 'Revised';
        $this->json($cr->put("/api/my/quizzes/$live/draft", ['definition' => $v2]));
        $this->submit($cr, $live);
        $this->assertSame(204, $cr->post("/api/my/quizzes/$live/withdraw")->status);
        $q = $this->quizRow($cr, $live);
        $this->assertSame(['published', 1, 2, null, true], [$q['status'], $q['liveVersion'], $q['latestVersion'], $q['pendingReviewVersion'], $q['canEdit']], 'withdrawing a revision keeps the quiz live');
        $this->assertSame('Networking basics', $this->title($s, $live));
        $this->assertSame([], $this->queueIds($adm));
        $this->assertSame(2, $this->submit($cr, $live)['quiz']['pendingReviewVersion'], 'the withdrawn revision can be submitted again');
    }

    public function testArchivingClearsPendingReviewAndHidesTheQuiz(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $s = $this->student('s@example.test');
        $id = $this->live($adm, $cr);
        $v2 = $this->sampleQuiz(); $v2['title'] = 'Revised';
        $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $v2]));
        $this->submit($cr, $id);
        $this->assertSame([$id], $this->queueIds($adm));
        $this->assertSame(204, $cr->post("/api/my/quizzes/$id/archive")->status);
        $q = $this->quizRow($cr, $id);
        $this->assertSame(['archived', null, false], [$q['status'], $q['pendingReviewVersion'], $q['canEdit']]);
        $this->assertSame([], $this->queueIds($adm), 'an archived quiz leaves the moderation queue');
        $this->assertSame('NOTHING_PENDING', $this->json($adm->post("/api/admin/moderation/quizzes/$id/approve", []), 409)['error']['code']);
        $this->assertSame(404, $s->get("/api/quizzes/$id")->status);
        $this->assertSame([], $this->listed($s));
        $this->assertSame(404, $s->post("/api/quizzes/$id/attempts")->status);
        $this->assertSame(404, $s->post("/api/quizzes/$id/rating", ['rating' => 5])->status);
        $this->assertSame(404, $s->post("/api/quizzes/$id/reports", ['reason' => 'Spam content'])->status);
        $this->assertSame('ARCHIVED', $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $v2]), 409)['error']['code']);
        $this->assertSame('ARCHIVED', $this->json($cr->post("/api/my/quizzes/$id/submit-for-review"), 409)['error']['code']);
    }

    public function testArchivedQuizzesFreeAnActiveSlot(): void
    {
        $this->boot(['community' => ['max_active_quizzes' => 1]]);
        $cr = $this->student('cr@example.test');
        $first = $this->mk($cr);
        $this->assertSame('TOO_MANY_QUIZZES', $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 409)['error']['code']);
        $this->assertSame(204, $cr->post("/api/my/quizzes/$first/archive")->status);
        $this->assertSame(201, $cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()])->status, 'archiving frees the slot');
    }

    public function testModerationRoutesAreAdminOnly(): void
    {
        $adm = $this->admin(); $cr = $this->student('cr@example.test'); $other = $this->student('o@example.test'); $anon = $this->client();
        $id = $this->mk($cr); $this->submit($cr, $id);
        $unknown = Ids::uuidv7();
        foreach ([['GET', '/api/admin/moderation/queue', null], ['POST', "/api/admin/moderation/quizzes/$id/approve", []], ['POST', "/api/admin/moderation/quizzes/$id/reject", ['note' => 'nope nope']],
                  ['GET', '/api/admin/reports', null], ['PATCH', "/api/admin/reports/$unknown", ['status' => 'resolved']]] as [$m, $p, $b]) {
            $this->assertSame(401, $anon->call($m, $p, $b)->status, "anonymous $m $p");
            $this->assertSame(403, $other->call($m, $p, $b)->status, "student $m $p");
            $this->assertSame(403, $cr->call($m, $p, $b)->status, "a creator cannot moderate their own quiz: $m $p");
        }
        $this->assertSame(['pending_review', 1], [$this->db->value('SELECT status FROM quizzes WHERE id = ?', [$id]), (int) $this->db->value('SELECT pending_review_version FROM quizzes WHERE id = ?', [$id])], 'nothing changed');
        $this->assertSame([$id], $this->queueIds($adm), 'the admin still sees it');
        $this->assertSame(404, $adm->post('/api/admin/moderation/quizzes/' . $unknown . '/approve', [])->status);
        $this->assertSame(400, $adm->post("/api/admin/moderation/quizzes/not-a-uuid/approve", [])->status);
    }

    public function testRatingsNeedARealAttemptAndPayTheCreatorOncePerRater(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $a = $this->student('a@example.test'); $b = $this->student('b@example.test'); $c = $this->student('c@example.test'); $anon = $this->client();
        $draft = $this->mk($cr);
        $id = $this->live($adm, $cr);
        $official = $this->publishQuiz($adm);
        $this->assertSame(401, $anon->post("/api/quizzes/$id/rating", ['rating' => 5])->status);
        $this->assertSame(403, $cr->post("/api/quizzes/$id/rating", ['rating' => 5])->status, 'you cannot rate your own quiz');
        $this->assertSame(403, $a->post("/api/quizzes/$id/rating", ['rating' => 5])->status, 'take the quiz before rating it');
        $this->assertSame(404, $a->post("/api/quizzes/$draft/rating", ['rating' => 5])->status, 'an unpublished quiz cannot be rated');
        $this->assertSame(404, $a->post("/api/quizzes/$official/rating", ['rating' => 5])->status, 'ratings are for community quizzes');
        $this->takeQuiz($a, $id); $this->takeQuiz($b, $id); $this->takeQuiz($c, $id, true, false);
        $this->assertSame(403, $c->post("/api/quizzes/$id/rating", ['rating' => 5])->status, 'an empty submission does not count as taking the quiz');
        foreach ([[], ['rating' => 0], ['rating' => 6], ['rating' => '5'], ['rating' => 4.5], ['rating' => 5, 'extra' => 1], ['rating' => 5, 'feedback' => str_repeat('x', 1001)]] as $bad) {
            $this->assertSame(400, $a->post("/api/quizzes/$id/rating", $bad)->status, json_encode($bad));
        }
        $paid = fn() => $this->count("SELECT COUNT(*) FROM xp_events WHERE reason = 'creator_rating'");

        $r = $this->json($a->post("/api/quizzes/$id/rating", ['rating' => 3, 'feedback' => 'ok']));
        $this->assertSame([3, 3.0, 1, 0], [$r['rating'], $r['average'], $r['count'], $paid()], 'a low rating pays nothing');
        $r = $this->json($a->post("/api/quizzes/$id/rating", ['rating' => 5]));
        $this->assertSame([5, 5.0, 1, 1], [$r['rating'], $r['average'], $r['count'], $paid()], 'changing a rating replaces it; the first high rating pays');
        $this->json($a->post("/api/quizzes/$id/rating", ['rating' => 5]));
        $this->assertSame(1, $paid(), 'the same rater never pays twice');
        $r = $this->json($b->post("/api/quizzes/$id/rating", ['rating' => 4]));
        $this->assertSame([4.5, 2, 2], [$r['average'], $r['count'], $paid()]);
        $this->assertSame(4, (int) $this->db->value("SELECT COALESCE(SUM(amount), 0) FROM xp_events WHERE reason = 'creator_rating' AND user_id = ?", [$this->userId('cr@example.test')]), 'the creator gets 2 XP per rater');
        $r = $this->json($a->post("/api/quizzes/$id/rating", ['rating' => 1]));
        $this->assertSame([2.5, 2, 2], [$r['average'], $r['count'], $paid()], 'lowering a rating changes the average but takes no XP back');
        $this->assertSame(['average' => 2.5, 'count' => 2], $this->listed($a)[$id]['rating']);
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = ?', [$id]), 'one rating per student and quiz');
    }

    public function testReportsAreValidatedDeduplicatedAndModerated(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $a = $this->student('a@example.test', 'Ada'); $b = $this->student('b@example.test', 'Ben'); $anon = $this->client();
        $draft = $this->mk($cr);
        $id = $this->live($adm, $cr);
        $official = $this->publishQuiz($adm);
        $this->assertSame(401, $anon->post("/api/quizzes/$id/reports", ['reason' => 'Spam content'])->status);
        $this->assertSame(403, $cr->post("/api/quizzes/$id/reports", ['reason' => 'Spam content'])->status, 'you cannot report your own quiz');
        $this->assertSame(404, $a->post("/api/quizzes/$draft/reports", ['reason' => 'Spam content'])->status, 'drafts are not public');
        $this->assertSame(404, $a->post("/api/quizzes/$official/reports", ['reason' => 'Spam content'])->status, 'reports are for community quizzes');
        foreach ([[], ['reason' => 'ab'], ['reason' => str_repeat('x', 201)], ['reason' => 'Spam content', 'description' => str_repeat('x', 2001)], ['reason' => 'Spam content', 'status' => 'resolved']] as $bad) {
            $this->assertSame(400, $a->post("/api/quizzes/$id/reports", $bad)->status, json_encode(array_map(fn($v) => is_string($v) ? substr($v, 0, 12) : $v, $bad)));
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_reports'), 'invalid reports store nothing');

        $ra = $this->json($a->post("/api/quizzes/$id/reports", ['reason' => 'Wrong answer key', 'description' => 'Q2 is wrong']), 201)['reportId'];
        $this->assertTrue(\AryaHub\Core\Ids::isUuid($ra));
        $this->assertSame('ALREADY_REPORTED', $this->json($a->post("/api/quizzes/$id/reports", ['reason' => 'Wrong answer key']), 409)['error']['code']);
        $rb = $this->json($b->post("/api/quizzes/$id/reports", ['reason' => 'Offensive text']), 201)['reportId'];
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'content_reported'"));

        $v2 = $this->sampleQuiz(); $v2['title'] = 'Revised';
        $this->json($cr->put("/api/my/quizzes/$id/draft", ['definition' => $v2]));
        $this->submit($cr, $id);
        $this->assertSame(2, $this->json($adm->get('/api/admin/moderation/queue'))['queue'][0]['openReports'], 'moderators see open reports next to the revision');

        $all = array_column($this->json($adm->get('/api/admin/reports'))['reports'], null, 'id');
        $this->assertSame([$ra, $rb], array_values(array_intersect([$ra, $rb], array_keys($all))));
        $this->assertSame(['Ada', 'open', $id, 'Wrong answer key', 'Q2 is wrong', null], [$all[$ra]['reporter']['displayName'], $all[$ra]['status'], $all[$ra]['quiz']['id'], $all[$ra]['reason'], $all[$ra]['description'], $all[$ra]['resolutionNote']]);
        $this->assertSame(204, $adm->patch("/api/admin/reports/$ra", ['status' => 'resolved', 'note' => 'Key corrected'])->status);
        $this->assertSame(204, $adm->patch("/api/admin/reports/$rb", ['status' => 'reviewing'])->status);
        $one = fn(string $st) => array_column($this->json($adm->get("/api/admin/reports?status=$st"))['reports'], 'id');
        $this->assertSame([[$ra], [$rb], []], [$one('resolved'), $one('reviewing'), $one('open')]);
        $done = array_column($this->json($adm->get('/api/admin/reports?status=resolved'))['reports'], null, 'id')[$ra];
        $this->assertSame('Key corrected', $done['resolutionNote']);
        $this->assertTrue($done['reviewedAt'] !== null);
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM audit_log WHERE entity_id = ? AND action = 'report.resolved'", [$ra]));
        $this->assertSame(1, $this->json($adm->get('/api/admin/moderation/queue'))['queue'][0]['openReports'], 'a resolved report no longer counts as open');

        $this->assertSame(201, $a->post("/api/quizzes/$id/reports", ['reason' => 'Still wrong'])->status, 'after resolution the same student may report again');
        $this->assertSame('ALREADY_REPORTED', $this->json($b->post("/api/quizzes/$id/reports", ['reason' => 'More text']), 409)['error']['code'], 'a report under review still blocks a duplicate');
        foreach ([['status' => 'open'], ['status' => 'closed'], [], ['status' => 'resolved', 'extra' => 1]] as $bad) { $this->assertSame(400, $adm->patch("/api/admin/reports/$ra", $bad)->status, json_encode($bad)); }
        $this->assertSame(404, $adm->patch('/api/admin/reports/' . Ids::uuidv7(), ['status' => 'dismissed'])->status);
        $this->assertSame(400, $adm->get('/api/admin/reports?status=bogus')->status);
    }

    public function testCreatorCardShowsOnlyApprovedWorkAndNoPrivateData(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $a = $this->student('a@example.test'); $b = $this->student('b@example.test'); $anon = $this->client();
        $crId = $this->userId('cr@example.test');
        $draft = $this->mk($cr);
        $this->assertSame(404, $a->get("/api/creators/$crId")->status, 'a creator with only a draft has no card');
        $this->assertSame(404, $a->get('/api/creators/' . $this->userId('a@example.test'))->status, 'a student without quizzes has no card, like an unknown id');
        $this->assertSame(404, $a->get('/api/creators/' . Ids::uuidv7())->status);
        $this->assertSame(400, $a->get('/api/creators/not-a-uuid')->status);
        $this->assertSame(401, $anon->get("/api/creators/$crId")->status);

        $this->submit($cr, $draft); $this->approve($adm, $draft);
        $pendingSecond = $this->mk($cr); $this->submit($cr, $pendingSecond);
        $res = $a->get("/api/creators/$crId");
        $card = $this->json($res)['creator'];
        $this->assertSame(['Creator', 1, 1, 0, 1], [$card['displayName'], $card['level'], $card['badgesEarned'], $card['creatorScore'], count($card['quizzes'])], 'a pending quiz is not on the card');
        $z = $card['quizzes'][0];
        $this->assertSame([$draft, 'Networking basics', 'easy', 4, null, 0], [$z['id'], $z['title'], $z['difficulty'], $z['questionCount'], $z['ratingAverage'], $z['ratingCount']]);
        foreach (['cr@example.test', (string) $this->db->value('SELECT analytics_id FROM users WHERE id = ?', [$crId])] as $private) { $this->assertNotContains($private, $res->body, 'the card must not expose private data'); }
        foreach (['email', 'analytics', 'password'] as $key) { $this->assertNotContains($key, strtolower($res->body)); }

        $this->assertSame(200, $cr->patch('/api/me', ['showOnLeaderboard' => false])->status);
        $this->assertSame('Creator', $this->json($a->get("/api/creators/$crId"))['creator']['displayName'], 'current, intentional behaviour: the card still names the creator after a leaderboard opt-out');

        $this->takeQuiz($a, $draft, true);
        $this->takeQuiz($cr, $draft, true);
        $this->partial($b, $draft);
        $this->assertSame(1, $this->json($a->get("/api/creators/$crId"))['creator']['creatorScore'], 'only other students who answered at least half count; the creator and a 1-of-4 attempt do not');
        $this->takeQuiz($a, $draft, true);
        $this->assertSame(1, $this->json($a->get("/api/creators/$crId"))['creator']['creatorScore'], 'a repeat attempt by the same student counts once');
        $this->takeQuiz($b, $draft, true);
        $this->assertSame(2, $this->json($a->get("/api/creators/$crId"))['creator']['creatorScore']);
        $this->json($a->post("/api/quizzes/$draft/rating", ['rating' => 5]));
        $z = $this->json($b->get("/api/creators/$crId"))['creator']['quizzes'][0];
        $this->assertSame([5.0, 1], [$z['ratingAverage'], $z['ratingCount']]);

        $this->assertSame(204, $cr->post("/api/my/quizzes/$draft/archive")->status);
        $this->assertSame(404, $a->get("/api/creators/$crId")->status, 'with no approved public quiz left the card disappears');
    }

    public function testMetricsStayAnonymousUntilEnoughDistinctStudentsTookTheQuiz(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $a = $this->student('a@example.test'); $b = $this->student('b@example.test'); $c = $this->student('c@example.test');
        $id = $this->live($adm, $cr);
        $metrics = fn() => $this->json($cr->get('/api/my/quizzes'))['quizzes'][0]['metrics'];
        $this->assertSame([0, 0, null], [$metrics()['completions'], $metrics()['uniqueTakers'], $metrics()['averagePercentage']]);
        $this->takeQuiz($a, $id, true); $this->takeQuiz($a, $id, true); $this->takeQuiz($b, $id, false);
        $m = $metrics();
        $this->assertSame([3, 2, null], [$m['completions'], $m['uniqueTakers'], $m['averagePercentage']], 'three attempts by two students stay below the anonymity threshold');
        $this->takeQuiz($cr, $id, true);
        $m = $metrics();
        $this->assertSame([3, 2, null], [$m['completions'], $m['uniqueTakers'], $m['averagePercentage']], "the creator's own attempts are not counted");
        $this->takeQuiz($c, $id, true);
        $m = $metrics();
        $this->assertSame([4, 3, 75.0], [$m['completions'], $m['uniqueTakers'], $m['averagePercentage']], 'with three distinct students the average (100, 100, 0, 100) is shown');
        $body = $cr->get('/api/my/quizzes')->body;
        foreach (['a@example.test', 'b@example.test', 'c@example.test', $this->userId('a@example.test'), $this->userId('b@example.test'), $this->userId('c@example.test')] as $who) { $this->assertNotContains($who, $body, 'metrics never say who took the quiz'); }
    }

    public function testCreatorCompletionRewardsCannotBeFarmed(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $a = $this->student('a@example.test'); $b = $this->student('b@example.test'); $c = $this->student('c@example.test');
        $id = $this->live($adm, $cr);
        $paid = fn() => $this->count("SELECT COUNT(*) FROM xp_events WHERE reason = 'creator_completion'");
        $this->assertSame(20, $this->xpOf('cr@example.test'));
        $this->takeQuiz($cr, $id, true);
        $this->assertSame([0, 20, 0], [$paid(), $this->xpOf('cr@example.test'), $this->count("SELECT COUNT(*) FROM xp_events WHERE reason IN ('quiz_completed', 'quiz_improved') AND user_id = ?", [$this->userId('cr@example.test')])], 'attempts on your own quiz pay nobody');
        $this->takeQuiz($a, $id, true, false);
        $this->assertSame([0, 0], [$paid(), $this->xpOf('a@example.test')], 'an empty submission pays nothing');
        $this->partial($b, $id);
        $this->assertSame([0, 20], [$paid(), $this->xpOf('cr@example.test')], 'answering fewer than half the questions pays the creator nothing');
        $this->assertTrue($this->xpOf('b@example.test') > 0, 'the student is still rewarded for a real attempt');

        $this->takeQuiz($a, $id, true);
        $this->assertSame([1, 22], [$paid(), $this->xpOf('cr@example.test')], "a classmate's first real attempt pays the creator");
        $this->takeQuiz($a, $id, true); $this->takeQuiz($a, $id, false);
        $this->assertSame([1, 22], [$paid(), $this->xpOf('cr@example.test')], 'repeat attempts by the same student never pay again');
        $this->takeQuiz($c, $id, false);
        $this->assertSame([2, 24], [$paid(), $this->xpOf('cr@example.test')], 'a different student pays once, even with wrong answers');
        $this->assertSame(7, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'community_quiz_attempted'"), 'every submitted attempt is recorded once');
    }

    public function testAdminCannotDirectlyPublishACommunityQuiz(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');

        $adm = $this->admin();
        $cr = $this->student('cr@example.test', 'Creator');

        $id = $this->mk($cr);

        $res = $adm->post("/api/admin/quizzes/$id/publish", [
            'versionNumber' => 1,
        ]);

        $this->assertSame(409, $res->status);

        $body = $this->json($res, 409);
        $this->assertSame('COMMUNITY_MODERATION_REQUIRED', $body['error']['code']);
        $this->assertTrue(
            str_contains(
                strtolower((string) ($body['error']['message'] ?? '')),
                'moderation'
            ),
            'The error should direct administrators to the moderation workflow.'
        );

        $q = $this->quizRow($cr, $id);
        $this->assertSame('draft', $q['status']);
        $this->assertSame(null, $q['pendingReviewVersion']);
    }

    public function testAdminArchivingACommunityQuizClearsPendingReview(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');

        $adm = $this->admin();
        $cr = $this->student('cr@example.test', 'Creator');

        $id = $this->live($adm, $cr);

        $v2 = $this->sampleQuiz();
        $v2['title'] = 'Revised';

        $this->json(
            $cr->put("/api/my/quizzes/$id/draft", ['definition' => $v2])
        );

        $this->submit($cr, $id);

        $this->assertSame([$id], $this->queueIds($adm));

        $this->assertSame(
            204,
            $adm->post("/api/admin/quizzes/$id/archive")->status
        );

        $q = $this->quizRow($cr, $id);

        $this->assertSame('archived', $q['status']);
        $this->assertSame(null, $q['pendingReviewVersion']);

        $this->assertSame(
            [],
            $this->queueIds($adm),
            'An archived community quiz must leave the moderation queue.'
        );
    }

    /** 0.3.7: other students see "first name + initial of the last name"; the owner and admins see the full name. */
    public function testOtherStudentsSeeAnAbbreviatedCreatorName(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('full@example.test', 'آریا عزیزی'); $a = $this->student('a1@example.test', 'Ben Taylor'); $old = $this->student('old1@example.test', 'Solo');
        $crId = $this->userId('full@example.test');
        $this->assertSame(200, $cr->patch('/api/me', ['showOnLeaderboard' => true])->status);
        $id = $this->live($adm, $cr);
        $this->takeQuiz($a, $id, true);
        $this->takeQuiz($old, $id, true);

        $short = 'آریا ع.';
        $this->assertSame($short, $this->listed($a)[$id]['creator']['displayName'], 'quiz list, seen by another student');
        $this->assertSame($short, $this->json($a->get("/api/quizzes/$id"))['quiz']['creator']['displayName'], 'quiz detail');
        $this->assertSame($short, $this->json($a->get("/api/creators/$crId"))['creator']['displayName'], 'creator card');
        $board = $this->json($a->get('/api/leaderboard/creators'))['leaderboard']['entries'];
        $this->assertSame([$crId, $short], [$board[0]['creatorId'], $board[0]['displayName']], 'creators leaderboard');
        foreach (["/api/quizzes/$id", "/api/creators/$crId", '/api/leaderboard/creators', '/api/quizzes?type=community'] as $path) {
            $this->assertNotContains('عزیزی', $a->get($path)->body, "$path never carries the last name to another student");
        }

        foreach ([['the creator', $cr], ['an admin', $adm]] as [$who, $c]) {
            $this->assertSame('آریا عزیزی', $this->listed($c)[$id]['creator']['displayName'], "list, $who");
            $this->assertSame('آریا عزیزی', $this->json($c->get("/api/quizzes/$id"))['quiz']['creator']['displayName'], "detail, $who");
            $this->assertSame('آریا عزیزی', $this->json($c->get("/api/creators/$crId"))['creator']['displayName'], "card, $who");
            $this->assertSame('آریا عزیزی', $this->json($c->get('/api/leaderboard/creators'))['leaderboard']['entries'][0]['displayName'], "creators leaderboard, $who");
        }
    }
}
