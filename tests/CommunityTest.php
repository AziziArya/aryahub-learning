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
}
