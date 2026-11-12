<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Modules\Gamification\XpRules;

/** XP, badges, streaks, challenges and leaderboards: all decided by the server from real events, never from request values. */
final class GamificationTest extends ApiTestCase
{
    private function ledger(string $email): array { return array_column($this->db->all('SELECT reason FROM xp_events WHERE user_id = ? ORDER BY created_at, id', [$this->userId($email)]), 'reason'); }

    private function done(Client $s, string $title): void
    {
        $t = $this->json($s->post('/api/workspace/tasks', ['title' => $title]), 201)['task'];
        $this->assertSame(200, $s->patch("/api/workspace/tasks/{$t['id']}", ['status' => 'completed'])->status);
    }

    private function overview(Client $s): array { return $this->json($s->get('/api/gamification'))['gamification']; }

    private function challenge(Client $adm, array $o = []): array
    {
        return $this->json($adm->post('/api/admin/challenges', $o + ['title' => 'Two quizzes', 'type' => 'quizzes_completed', 'target' => 2, 'startAt' => '2026-04-30T00:00:00Z', 'endAt' => '2026-05-10T00:00:00Z', 'status' => 'active', 'rewardXp' => 30]), 201)['challenge'];
    }

    public function testLevelsFollowAFixedPublicFormula(): void
    {
        foreach ([[0, 1], [49, 1], [50, 2], [199, 2], [200, 3], [449, 3], [450, 4]] as [$xp, $lvl]) { $this->assertSame($lvl, XpRules::level($xp), "$xp xp"); }
        $this->assertSame([0, 50, 200], [XpRules::floorOf(1), XpRules::floorOf(2), XpRules::floorOf(3)]);
        $s = $this->student('lv@example.test');
        $this->assertSame([0, 1, 0, 50], [$this->overview($s)['xp'], $this->overview($s)['level'], $this->overview($s)['levelStartsAt'], $this->overview($s)['nextLevelAt']]);
    }

    public function testQuizXpPaysFirstCompletionThenOnlyRealImprovement(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $s = $this->student('q@example.test'); $q = $this->publishQuiz($adm);
        $r1 = $this->takeQuiz($s, $q, false);
        $this->assertSame(10, $this->xpOf('q@example.test'), 'first completion: 10 + 0 for 0%');
        $this->takeQuiz($s, $q, true);
        $this->assertSame(20, $this->xpOf('q@example.test'), 'improving 0% -> 100% pays 10 more');
        $r3 = $this->takeQuiz($s, $q, true);
        $this->assertSame(20, $this->xpOf('q@example.test'), 'repeating the same score pays nothing');
        $this->assertSame(['quiz_completed', 'quiz_improved'], $this->ledger('q@example.test'));
        $s->post("/api/attempts/{$r3['attemptId']}/submit"); $s->post("/api/attempts/{$r1['attemptId']}/submit");
        $this->assertSame(20, $this->xpOf('q@example.test'), 'a retried submit never pays twice');
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'xp_awarded'"));
    }

    public function testEmptySubmitsPayNothingAndDoNotCountAsAFirstAttempt(): void
    {
        $adm = $this->admin(); $s = $this->student('e@example.test'); $q = $this->publishQuiz($adm);
        $this->takeQuiz($s, $q, true, false);
        $this->assertSame(0, $this->xpOf('e@example.test'), 'submitting without answering is not rewarded');
        $earned = array_filter($this->json($s->get('/api/gamification/badges'))['badges'], fn($b) => $b['earned']);
        $this->assertSame([], array_values($earned), 'no badge for an empty submit either');
        $this->takeQuiz($s, $q, true);
        $this->assertSame(20, $this->xpOf('e@example.test'), 'the first REAL attempt still earns the first-completion reward');
    }

    public function testDailyCapsBoundWhatRepetitionCanEarn(): void
    {
        $this->boot(['xp' => ['quiz_daily_cap' => 15, 'assignment_daily_cap' => 20]]);
        $adm = $this->admin(); $s = $this->student('cap@example.test');
        $q1 = $this->publishQuiz($adm); $q2 = $this->publishQuiz($adm);
        $this->takeQuiz($s, $q1, true); $this->takeQuiz($s, $q2, true);
        $this->assertSame(15, $this->xpOf('cap@example.test'), '20 is trimmed to the 15 left in the cap, the second quiz pays 0');
        $ids = [];
        foreach (['A', 'B'] as $t) { $ids[] = $this->json($adm->post('/api/admin/assignments', ['title' => $t, 'status' => 'published']), 201)['assignment']['id']; }
        foreach ($ids as $id) { $this->assertSame(200, $s->put("/api/assignments/$id/state", ['status' => 'completed'])->status); }
        $this->assertSame(15 + 20, $this->xpOf('cap@example.test'), 'assignments: 15 + the 5 that fit under a cap of 20');
    }

    public function testAssignmentXpIsPaidOnceEvenIfReopened(): void
    {
        $adm = $this->admin(); $s = $this->student('as@example.test');
        $id = $this->json($adm->post('/api/admin/assignments', ['title' => 'A', 'status' => 'published']), 201)['assignment']['id'];
        foreach (['completed', 'completed', 'not_started', 'completed'] as $st) { $s->put("/api/assignments/$id/state", ['status' => $st]); }
        $this->assertSame(15, $this->xpOf('as@example.test'));
        $this->assertSame(['assignment_completed'], $this->ledger('as@example.test'));
    }

    public function testTrivialTaskFarmingIsCapped(): void
    {
        $s = $this->student('tf@example.test');
        for ($i = 1; $i <= 7; $i++) { $this->done($s, "t$i"); }
        $this->assertSame(15, $this->xpOf('tf@example.test'), '7 tasks x 3 XP, but 15 XP is the daily cap for tasks');
        $t = $this->json($s->get('/api/workspace/tasks?status=completed'))['tasks'][0];
        $s->patch("/api/workspace/tasks/{$t['id']}", ['status' => 'pending']); $s->patch("/api/workspace/tasks/{$t['id']}", ['status' => 'completed']);
        $this->assertSame(15, $this->xpOf('tf@example.test'), 'reopening and re-completing never pays again');
    }

    public function testBadgesAreAwardedByTheServerOnceWithVisibleProgress(): void
    {
        $adm = $this->admin(); $s = $this->student('b@example.test'); $q = $this->publishQuiz($adm);
        $before = array_column($this->json($s->get('/api/gamification/badges'))['badges'], null, 'code');
        $this->assertSame([false, ['current' => 0, 'target' => 1]], [$before['first_quiz']['earned'], $before['first_quiz']['progress']]);
        $this->takeQuiz($s, $q, true); $this->takeQuiz($s, $q, true);
        $b = array_column($this->json($s->get('/api/gamification/badges'))['badges'], null, 'code');
        $this->assertSame([true, true, false], [$b['first_quiz']['earned'], $b['perfect_score']['earned'], $b['quiz_5']['earned']]);
        $this->assertSame(['current' => 1, 'target' => 5], $b['quiz_5']['progress'], 'distinct quizzes: repeating one quiz does not advance quiz_5');
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'badge_awarded'"), 'one event per badge, never repeated');
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM user_badges'));
        $this->assertSame(2, $this->overview($s)['badgesEarned']);
        $this->assertSame(403, $s->get('/api/admin/badges')->status);
        $a = array_column($this->json($adm->get('/api/admin/badges'))['badges'], 'awarded', 'code');
        $this->assertSame([1, 0], [$a['first_quiz'], $a['quiz_5']]);
    }

    public function testStreakCountsRealActivityDaysInTheStudentsOwnTimezone(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $s = $this->student('st@example.test');
        $this->assertSame(200, $s->patch('/api/me', ['timezone' => 'Asia/Tehran'])->status);
        $cur = fn() => [$this->overview($s)['streak']['current'], $this->overview($s)['streak']['longest']];
        $this->assertSame([0, 0], $cur());
        $this->freezeAt('2026-05-01 21:00:00'); $this->done($s, 'd1');   // 00:30 on May 2 in Tehran
        $this->assertSame([1, 1], $cur());
        $this->freezeAt('2026-05-02 10:00:00'); $this->done($s, 'd1b');   // still May 2 in Tehran
        $this->assertSame([1, 1], $cur(), 'two activities on one local day are one streak day');
        $this->freezeAt('2026-05-03 10:00:00'); $this->done($s, 'd2');
        $this->assertSame([2, 2], $cur());
        $this->freezeAt('2026-05-04 10:00:00'); $this->done($s, 'd3');
        $this->assertSame([3, 3], $cur());
        $badges = array_column($this->json($s->get('/api/gamification/badges'))['badges'], 'earned', 'code');
        $this->assertSame([true, false], [$badges['streak_3'], $badges['streak_7']]);
        $this->freezeAt('2026-05-05 12:00:00');
        $this->assertSame([3, 3], $cur(), 'today is not over yet: yesterday keeps the streak alive');
        $this->freezeAt('2026-05-06 12:00:00');
        $this->assertSame(200, $s->login('st@example.test')->status);
        $this->assertSame([0, 3], $cur(), 'a missed day resets it, and signing in does not count');
        $this->freezeAt('2026-05-07 10:00:00'); $this->done($s, 'd4');
        $this->assertSame([1, 3], $cur());
    }

    public function testChallengeProgressIsComputedFromRealDistinctQuizzesInsideTheWindow(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $s = $this->student('c@example.test');
        $q1 = $this->publishQuiz($adm); $q2 = $this->publishQuiz($adm);
        $this->takeQuiz($s, $q1, true);                        // before joining: must not count
        $this->freezeAt('2026-05-01 10:05:00');
        $c = $this->challenge($adm);
        $xp0 = $this->xpOf('c@example.test');
        $j = $this->json($s->post("/api/challenges/{$c['id']}/join"))['challenge'];
        $this->assertSame([true, 0, false, 'running'], [$j['joined'], $j['progress'], $j['completed'], $j['phase']]);
        $this->assertSame($j['progress'], $this->json($s->post("/api/challenges/{$c['id']}/join"))['challenge']['progress'], 'joining twice is harmless');
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'challenge_started'"));
        $this->freezeAt('2026-05-01 10:10:00'); $this->takeQuiz($s, $q1, true); $this->takeQuiz($s, $q1, true);
        $this->assertSame(1, $this->json($s->get("/api/challenges/{$c['id']}"))['challenge']['progress'], 'the same quiz twice counts once');
        $this->freezeAt('2026-05-01 10:20:00'); $this->takeQuiz($s, $q2, true);
        $d = $this->json($s->get("/api/challenges/{$c['id']}"))['challenge'];
        $this->assertSame([2, true], [$d['progress'], $d['completed']]);
        $reward = $this->xpOf('c@example.test') - $xp0;
        $this->assertSame(30, (int) $this->db->value("SELECT SUM(amount) FROM xp_events WHERE source_type = 'challenge'"), 'the reward is paid');
        $this->json($s->get('/api/challenges')); $this->json($s->get("/api/challenges/{$c['id']}"));
        $this->assertSame(30, (int) $this->db->value("SELECT SUM(amount) FROM xp_events WHERE source_type = 'challenge'"), 'reading never pays again');
        $this->assertSame([1, 1], [$this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'challenge_completed'"), $this->count("SELECT COUNT(*) FROM user_badges ub JOIN badges b ON b.id = ub.badge_id WHERE b.code = 'challenger'")]);
        $this->assertTrue($reward >= 30);
    }

    public function testChallengeRulesCannotBeBypassedByTheClient(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $s = $this->student('cb@example.test'); $q = $this->publishQuiz($adm);
        $c = $this->challenge($adm, ['target' => 1, 'config' => ['minPercentage' => 100]]);
        $s->post("/api/challenges/{$c['id']}/join"); $this->freezeAt('2026-05-01 10:01:00');
        $this->takeQuiz($s, $q, false);
        $this->assertSame([0, false], [$this->json($s->get("/api/challenges/{$c['id']}"))['challenge']['progress'], $this->json($s->get("/api/challenges/{$c['id']}"))['challenge']['completed']], 'minPercentage 100 is enforced');
        foreach ([['POST', "/api/challenges/{$c['id']}/progress"], ['PUT', "/api/challenges/{$c['id']}"], ['PATCH', "/api/challenges/{$c['id']}"]] as [$m, $p]) { $this->assertTrue(in_array($s->call($m, $p, ['progress' => 99])->status, [404, 405], true), "$m $p"); }
        $again = $this->json($s->post("/api/challenges/{$c['id']}/join", ['progress' => 99]))['challenge'];
        $this->assertSame(0, $again['progress'], 'a progress value in the body is ignored, not trusted');
        $draft = $this->challenge($adm, ['status' => 'draft']); $future = $this->challenge($adm, ['startAt' => '2026-06-01T00:00:00Z', 'endAt' => '2026-06-10T00:00:00Z']); $past = $this->challenge($adm, ['startAt' => '2026-04-01T00:00:00Z', 'endAt' => '2026-04-10T00:00:00Z']);
        $this->assertSame(404, $s->post("/api/challenges/{$draft['id']}/join")->status, 'drafts are invisible');
        $this->assertSame('NOT_JOINABLE', $this->json($s->post("/api/challenges/{$future['id']}/join"), 409)['error']['code']);
        $this->assertSame('NOT_JOINABLE', $this->json($s->post("/api/challenges/{$past['id']}/join"), 409)['error']['code']);
        $phase = array_column($this->json($s->get('/api/challenges'))['challenges'], 'phase', 'id');
        $this->assertSame(['upcoming', 'finished'], [$phase[$future['id']], $phase[$past['id']]]);
        $this->assertSame(409, $adm->patch("/api/admin/challenges/{$c['id']}", ['target' => 5])->status, 'rules cannot move under participants');
        $this->assertSame(200, $adm->patch("/api/admin/challenges/{$c['id']}", ['title' => 'Renamed', 'status' => 'ended'])->status);
        $this->assertSame('NOT_JOINABLE', $this->json($s->post("/api/challenges/{$c['id']}/join"), 409)['error']['code'], 'an ended challenge is closed');
    }

    public function testChallengeAdministrationValidatesAndIsAdminOnly(): void
    {
        $adm = $this->admin(); $s = $this->student(); $anon = $this->client();
        $ok = ['title' => 'T', 'type' => 'tasks_completed', 'target' => 3, 'startAt' => '2026-05-01T00:00:00Z', 'endAt' => '2026-05-08T00:00:00Z'];
        foreach ([['GET', '/api/admin/challenges'], ['POST', '/api/admin/challenges'], ['PATCH', '/api/admin/challenges/' . \AryaHub\Core\Ids::uuidv7()]] as [$m, $p]) {
            $this->assertSame([401, 403], [$anon->call($m, $p, $ok)->status, $s->call($m, $p, $ok)->status], "$m $p");
        }
        foreach ([['target' => 0], ['target' => 10001], ['type' => 'clicks'], ['rewardXp' => 501], ['rewardXp' => -1], ['endAt' => '2026-04-01T00:00:00Z'], ['startAt' => 'soon'], ['config' => ['x' => 1]], ['config' => ['minPercentage' => 101]], ['xp' => 5], ['title' => '']] as $bad) {
            $this->assertSame(400, $adm->post('/api/admin/challenges', $bad + $ok)->status, json_encode($bad));
        }
        $c = $this->json($adm->post('/api/admin/challenges', $ok), 201)['challenge'];
        $this->assertSame(0, count($this->json($s->get('/api/challenges'))['challenges']), 'a draft is invisible to students');
        $this->assertSame(200, $adm->patch("/api/admin/challenges/{$c['id']}", ['target' => 4, 'status' => 'active'])->status, 'free to edit before anyone joined');
        $this->assertSame(1, count($this->json($s->get('/api/challenges'))['challenges']));
        $this->assertSame(400, $adm->patch("/api/admin/challenges/{$c['id']}", [])->status);
        $this->assertTrue($this->count("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'challenge'") >= 2, 'audited');
    }

    public function testLeaderboardIsTransparentPrivateAndPeriodAware(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $q = $this->publishQuiz($adm);
        $a = $this->student('la@example.test', 'Ada'); $b = $this->student('lb@example.test', 'Ben'); $c = $this->student('lc@example.test', 'Cy');
        $this->takeQuiz($a, $q, true); $this->takeQuiz($b, $q, false); $this->takeQuiz($c, $q, false);
        $this->assertSame(200, $c->patch('/api/me', ['showOnLeaderboard' => false])->status);
        $view = fn(Client $x, string $p = 'week') => $this->json($x->get("/api/leaderboard?period=$p"))['leaderboard'];
        $va = $view($a);
        $this->assertSame([['Ada', 1, 20, true], ['Ben', 2, 10, false]], array_map(fn($e) => [$e['displayName'], $e['rank'], $e['xp'], $e['isMe']], $va['entries']), 'a hidden student is not listed');
        $this->assertSame(\AryaHub\Modules\Gamification\LeaderboardService::FORMULA_XP, $va['formula']);
        $vc = $view($c);
        $this->assertSame([2, 10, true], [$vc['me']['rank'], $vc['me']['xp'], $vc['me']['hidden']], 'the hidden student still sees their own standing');
        $this->assertSame(['Ada', 'Ben'], array_column($vc['entries'], 'displayName'));
        $json = json_encode($va);
        foreach (['example.test', $this->userId('la@example.test'), 'email', 'userId'] as $leak) { $this->assertNotContains($leak, $json, "leaderboard must not expose $leak"); }
        $this->freezeAt('2026-05-09 10:00:00');
        $this->assertSame([[], null], [$view($a)['entries'], $view($a)['me']['rank']], 'XP from 8 days ago is outside the weekly view');
        $this->assertSame(['Ada', 'Ben'], array_column($view($a, 'all')['entries'], 'displayName'));
        $this->assertSame(400, $a->get('/api/leaderboard?period=year')->status);
        $this->assertSame(401, $this->client()->get('/api/leaderboard')->status);
    }

    public function testGamificationEndpointsAreReadOnlyAndNeedSignIn(): void
    {
        $s = $this->student(); $anon = $this->client();
        foreach (['/api/gamification', '/api/gamification/badges', '/api/gamification/xp', '/api/leaderboard', '/api/leaderboard/creators', '/api/challenges'] as $p) {
            $this->assertSame(401, $anon->get($p)->status, $p);
            $this->assertSame(200, $s->get($p)->status, $p);
            $this->assertSame(405, $s->post($p, ['xp' => 1000])->status, "no way to POST to $p");
        }
        $this->assertSame(400, $s->patch('/api/me', ['xp' => 1000])->status, 'xp is not a profile field');
        $this->assertSame(400, $s->patch('/api/workspace/tasks/' . \AryaHub\Core\Ids::uuidv7(), ['xp' => 5])->status);
        $h = $this->json($s->get('/api/gamification/xp?page=1&pageSize=5'));
        $this->assertSame([[], 0], [$h['xp'], $h['total']]);
    }
}
