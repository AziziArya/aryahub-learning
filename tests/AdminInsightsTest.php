<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** Read-only admin insight endpoints: audit log, security events, analytics overview (ranges are half-open, UTC; metadata is whitelisted). */
final class AdminInsightsTest extends ApiTestCase
{
    private const NOW = '2026-05-10 12:00:00';

    private function auditRow(string $at, ?string $actor, string $action, string $type, ?string $id = null, array $meta = []): void
    {
        $this->freezeAt($at); $this->app['audit']->audit($actor, $action, $type, $id, $meta);
    }

    private function secRow(string $at, ?string $user, string $type, ?string $device = null, array $meta = []): void
    {
        $this->freezeAt($at); $this->app['audit']->security($user, $type, $device, $meta);
    }

    private function evt(string $at, string $email, string $name): void
    {
        $this->freezeAt($at); $this->app['events']->record($this->userId($email), $name);
    }

    /** @return array<string, mixed> */
    private function ov(Client $adm, string $qs = ''): array { return $this->json($adm->get('/api/admin/analytics/overview' . $qs))['overview']; }

    /** @return list<string> */
    private function actions(Client $adm, string $qs = ''): array { return array_column($this->json($adm->get('/api/admin/audit' . $qs))['audit'], 'action'); }

    private function community(Client $adm, Client $cr): string
    {
        $id = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($cr->post("/api/my/quizzes/$id/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$id/approve", []));
        return $id;
    }

    public function testTheInsightRoutesAreAdminOnlyAndReadOnly(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $s = $this->student('s@example.test'); $anon = $this->client();
        foreach (['/api/admin/audit', '/api/admin/security-events', '/api/admin/analytics/overview'] as $p) {
            $this->assertSame(401, $anon->get($p)->status, "anonymous $p");
            $this->assertSame(403, $s->get($p)->status, "student $p");
            $this->assertSame(200, $adm->get($p)->status, "admin $p");
            $this->assertSame(405, $adm->post($p, [])->status, "$p is read-only");
        }
    }

    public function testAuditIsNewestFirstPagedAndUsesAHalfOpenWindow(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $aid = $this->userId('admin@example.test');
        $this->db->exec('DELETE FROM audit_log');
        $this->auditRow('2026-04-10 12:00:00', $aid, 'old.before', 'x');
        $this->auditRow('2026-04-11 00:00:00', $aid, 'edge.from', 'x');
        foreach ([1, 2, 3, 4, 5] as $i) { $this->auditRow("2026-05-10 12:00:0$i", $aid, "row.$i", 'x', "id$i"); }
        $this->auditRow('2026-05-11 00:00:00', $aid, 'edge.to', 'x');
        $this->freezeAt('2026-05-10 12:30:00');
        $res = $this->json($adm->get('/api/admin/audit'));
        $this->assertSame(['row.5', 'row.4', 'row.3', 'row.2', 'row.1', 'edge.from'], array_column($res['audit'], 'action'), 'newest first; the instant `from` is in, the instant `to` and anything older than the default 30 days are out');
        $this->assertSame([6, 1, 25, '2026-04-11T00:00:00.000Z', '2026-05-11T00:00:00.000Z'], [$res['total'], $res['page'], $res['pageSize'], $res['from'], $res['to']]);
        $this->assertSame(['row.3', 'row.2'], $this->actions($adm, '?pageSize=2&page=2'));
        $this->assertSame(['row.1', 'edge.from'], $this->actions($adm, '?pageSize=2&page=3'));
        $this->assertSame([], $this->actions($adm, '?pageSize=2&page=4'), 'past the end is empty, not an error');
        $this->assertSame(['row.3', 'row.2'], $this->actions($adm, '?from=2026-05-10T12:00:02Z&to=2026-05-10T12:00:04Z'), '[from, to): :02 is in, :04 is out');
        $row = $res['audit'][0];
        $this->assertSame([true, 'id5', '2026-05-10T12:00:05.000Z'], [\AryaHub\Core\Ids::isUuid($row['id']), $row['entityId'], $row['createdAt']]);
    }

    public function testAuditFiltersCombineAndTreatWildcardsLiterally(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $a = $this->student('a@example.test'); $aid = $this->userId('admin@example.test'); $sid = $this->userId('a@example.test');
        $this->db->exec('DELETE FROM audit_log');
        $this->auditRow('2026-05-10 12:00:01', $aid, 'quiz.created', 'quiz', 'Q1');
        $this->auditRow('2026-05-10 12:00:02', $aid, 'quiz.approved', 'quiz', 'Q1');
        $this->auditRow('2026-05-10 12:00:03', $sid, 'quiz.draft_saved', 'quiz', 'Q2');
        $this->auditRow('2026-05-10 12:00:04', $aid, 'device.revoked', 'device', 'D1');
        $this->auditRow('2026-05-10 12:00:05', $aid, 'assignments.links_changed', 'assignment', 'A1');
        $this->auditRow('2026-05-10 12:00:06', null, 'system.cleanup', 'system');
        $this->freezeAt('2026-05-10 12:30:00');
        $this->assertSame(['quiz.created'], $this->actions($adm, '?action=quiz.created'));
        $this->assertSame(['quiz.draft_saved', 'quiz.approved', 'quiz.created'], $this->actions($adm, '?actionPrefix=quiz.'));
        $this->assertSame([], $this->actions($adm, '?actionPrefix=quiz_'), 'an underscore in the prefix is literal, not a wildcard');
        $this->assertSame(['assignments.links_changed'], $this->actions($adm, '?actionPrefix=assignments.links'));
        $this->assertSame(['quiz.draft_saved', 'quiz.approved', 'quiz.created'], $this->actions($adm, '?entityType=quiz'));
        $this->assertSame(['quiz.approved', 'quiz.created'], $this->actions($adm, '?entityId=Q1'));
        $this->assertSame(['quiz.draft_saved'], $this->actions($adm, "?actorId=$sid"), 'a student action is attributed to the student');
        $this->assertSame(['assignments.links_changed', 'device.revoked', 'quiz.approved', 'quiz.created'], $this->actions($adm, "?actorId=$aid"));
        $this->assertSame(['quiz.approved', 'quiz.created'], $this->actions($adm, "?entityType=quiz&actorId=$aid"));
        $none = $this->json($adm->get('/api/admin/audit?action=nothing.here'));
        $this->assertSame([[], 0], [$none['audit'], $none['total']]);
    }

    public function testAuditRejectsBadInputAndCapsTheRangeAtNinetyDays(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin();
        foreach (['page=0', 'pageSize=0', 'pageSize=101', 'page=x', 'actorId=not-a-uuid', 'action=' . rawurlencode('Bad Action'), 'actionPrefix=' . rawurlencode('A%'), 'entityType=Quiz', 'entityId=' . rawurlencode('a b'),
                  'from=yesterday', 'to=nope', 'from=2026-05-10T12:00:00Z&to=2026-05-10T12:00:00Z', 'from=2026-05-11T00:00:00Z&to=2026-05-10T00:00:00Z', 'from=2026-01-01T00:00:00Z',
                  'from=2026-02-09T23:59:59Z&to=2026-05-11T00:00:00Z', 'foo=1'] as $qs) {
            $this->assertSame(400, $adm->get("/api/admin/audit?$qs")->status, $qs);
        }
        $this->assertSame(200, $adm->get('/api/admin/audit?pageSize=100')->status, 'pageSize 100 is the maximum');
        $this->assertSame(200, $adm->get('/api/admin/audit?from=2026-02-10T00:00:00Z&to=2026-05-11T00:00:00Z')->status, 'exactly 90 days is allowed');
    }

    public function testAuditMetadataIsWhitelistedAndTheActorIsMinimal(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $aid = $this->userId('admin@example.test');
        $pw = (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$aid]);
        $this->db->exec('DELETE FROM audit_log');
        $this->auditRow('2026-05-10 12:00:01', $aid, 'user.role_changed', 'user', 'U1', ['from' => 'student', 'to' => 'admin', 'password_hash' => 'SECRETHASH', 'token' => 'TOKENVALUE', 'nested' => ['x' => 1],
            'fields' => ['a', 'b'], 'sets' => ['resourceIds'], 'type' => str_repeat('x', 300), 'version' => 3, 'creator' => 'someone', 'status' => ['from' => 'draft', 'to' => 'published', 'deep' => ['no' => 1]]]);
        $this->auditRow('2026-05-10 12:00:02', null, 'system.noop', 'system', null, ['internal' => 'hidden']);
        $this->freezeAt('2026-05-10 12:30:00');
        $res = $adm->get('/api/admin/audit');
        $rows = $this->json($res)['audit'];
        $this->assertSame(['from' => 'student', 'to' => 'admin', 'fields' => ['a', 'b'], 'sets' => ['resourceIds'], 'type' => str_repeat('x', 200), 'version' => 3, 'creator' => 'someone', 'status' => ['from' => 'draft', 'to' => 'published']], $rows[1]['metadata'],
            'only whitelisted keys, scalars/flat lists only, strings cut at 200 characters');
        $this->assertSame([null, []], [$rows[0]['actor'], $rows[0]['metadata']], 'a row without an actor, and with only unlisted keys, is still shown');
        $this->assertSame(['id' => $aid, 'displayName' => 'Admin'], $rows[1]['actor']);
        foreach (['SECRETHASH', 'TOKENVALUE', 'hidden', 'example.test', $pw] as $secret) { $this->assertNotContains($secret, $res->body, 'the audit viewer must not leak this'); }
    }

    public function testSecurityEventsShowWhoAndWhichDeviceButNoSecrets(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $a = $this->student('a@example.test', 'Ada'); $b = $this->student('b@example.test', 'Ben');
        $ua = $this->userId('a@example.test'); $ub = $this->userId('b@example.test'); $dev = (string) $this->db->value('SELECT id FROM devices WHERE user_id = ?', [$ua]);
        $this->db->exec('DELETE FROM security_events');
        $this->secRow('2026-04-10 12:00:00', $ua, 'login_failed');
        $this->secRow('2026-04-11 00:00:00', $ua, 'login_failed');
        $this->secRow('2026-05-10 12:00:01', null, 'login_failed');
        $this->secRow('2026-05-10 12:00:02', $ua, 'device_flagged', $dev, ['recognizedCount' => 2]);
        $this->secRow('2026-05-10 12:00:03', $ub, 'password_changed', null, ['otherSessionsRevoked' => 1]);
        $this->secRow('2026-05-10 12:00:04', $ua, 'login_blocked', $dev, ['reason' => 'device_revoked']);
        $this->secRow('2026-05-11 00:00:00', $ua, 'login_failed');
        $this->freezeAt('2026-05-10 12:30:00');
        $res = $this->json($adm->get('/api/admin/security-events'));
        $e = $res['events'];
        $this->assertSame(['login_blocked', 'password_changed', 'device_flagged', 'login_failed', 'login_failed'], array_column($e, 'type'), 'newest first, [from, to) window');
        $this->assertSame([5, 1, 25, '2026-04-11T00:00:00.000Z', '2026-05-11T00:00:00.000Z'], [$res['total'], $res['page'], $res['pageSize'], $res['from'], $res['to']]);
        $this->assertSame(['id' => $ua, 'displayName' => 'Ada'], $e[0]['user']);
        $this->assertSame(['id' => $dev, 'type' => 'desktop', 'browser' => 'Chrome', 'os' => 'Linux', 'status' => 'recognized'], $e[0]['device']);
        $this->assertSame(['reason' => 'device_revoked'], $e[0]['metadata']);
        $this->assertSame([['id' => $ub, 'displayName' => 'Ben'], null, ['otherSessionsRevoked' => 1]], [$e[1]['user'], $e[1]['device'], $e[1]['metadata']]);
        $this->assertSame([null, null, []], [$e[3]['user'], $e[3]['device'], $e[3]['metadata']], 'a failed sign-in for an unknown account has no user (no email is ever stored)');
        $p = $this->json($adm->get('/api/admin/security-events?pageSize=2&page=2'));
        $this->assertSame([5, ['device_flagged', 'login_failed']], [$p['total'], array_column($p['events'], 'type')]);
    }

    public function testSecurityEventsNeverExposeHashesTokensAnalyticsIdsOrUnlistedMetadata(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $a = $this->student('a@example.test', 'Ada'); $ua = $this->userId('a@example.test'); $dev = (string) $this->db->value('SELECT id FROM devices WHERE user_id = ?', [$ua]);
        $secrets = [(string) $this->db->value('SELECT identifier_hash FROM devices WHERE id = ?', [$dev]), (string) $this->db->value('SELECT token_hash FROM sessions WHERE user_id = ? LIMIT 1', [$ua]),
                    (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$ua]), (string) $this->db->value('SELECT analytics_id FROM users WHERE id = ?', [$ua]), 'a@example.test', '203.0.113.5', 'TOKENVALUE-1234'];
        $this->db->exec('DELETE FROM security_events');
        $this->secRow('2026-05-10 12:00:01', $ua, 'device_flagged', $dev, ['recognizedCount' => 2, 'identifier_hash' => $secrets[0], 'token' => 'TOKENVALUE-1234', 'ip' => '203.0.113.5', 'email' => 'a@example.test', 'deviceHash' => $secrets[0]]);
        $this->freezeAt('2026-05-10 12:30:00');
        $res = $adm->get('/api/admin/security-events');
        $this->assertSame(['recognizedCount' => 2], $this->json($res)['events'][0]['metadata'], 'only whitelisted metadata keys');
        foreach ($secrets as $s) { $this->assertNotContains($s, $res->body, 'the security viewer must not leak this'); }
        foreach (['identifier', 'token', 'password', 'analytics'] as $word) { $this->assertNotContains($word, strtolower($res->body), "no field named like $word"); }
    }

    public function testSecurityEventFiltersAndValidation(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $a = $this->student('a@example.test'); $b = $this->student('b@example.test'); $ua = $this->userId('a@example.test'); $ub = $this->userId('b@example.test');
        $this->db->exec('DELETE FROM security_events');
        $this->secRow('2026-05-10 12:00:01', $ua, 'login_failed');
        $this->secRow('2026-05-10 12:00:02', $ua, 'device_flagged');
        $this->secRow('2026-05-10 12:00:03', $ub, 'login_failed');
        $this->secRow('2026-05-10 12:00:04', null, 'login_failed');
        $this->freezeAt('2026-05-10 12:30:00');
        $get = fn(string $qs) => $this->json($adm->get('/api/admin/security-events' . $qs))['events'];
        $this->assertSame([null, $ub, $ua], array_map(fn($x) => $x['user']['id'] ?? null, $get('?type=login_failed')));
        $this->assertSame(['device_flagged', 'login_failed'], array_column($get("?userId=$ua"), 'type'));
        $this->assertSame(1, count($get("?type=login_failed&userId=$ub")));
        $this->assertSame([], $get('?type=password_changed'));
        $this->assertSame(['login_failed', 'device_flagged'], array_column($get('?from=2026-05-10T12:00:02Z&to=2026-05-10T12:00:04Z'), 'type'), '[from, to): :02 and :03 are in, :04 is out');
        foreach (['type=bogus', 'userId=nope', 'pageSize=101', 'page=0', 'from=2026-05-10T12:00:00Z&to=2026-05-10T12:00:00Z', 'from=2026-01-01T00:00:00Z', 'foo=1'] as $qs) { $this->assertSame(400, $adm->get("/api/admin/security-events?$qs")->status, $qs); }
    }

    public function testOverviewValidatesDaysAndReturnsTheRequestedWindow(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin();
        foreach (['days=0', 'days=91', 'days=abc', 'days=-1', 'days=7.5', 'days=', 'x=1', 'days=7&x=1'] as $qs) { $this->assertSame(400, $adm->get("/api/admin/analytics/overview?$qs")->status, $qs); }
        $this->assertSame(['2026-05-04T00:00:00.000Z', '2026-05-11T00:00:00.000Z', 7], array_values($this->ov($adm)['window']), 'the default is 7 whole UTC days ending with today');
        $this->assertSame(['2026-05-10T00:00:00.000Z', '2026-05-11T00:00:00.000Z', 1], array_values($this->ov($adm, '?days=1')['window']));
        foreach ([1, 30, 90] as $d) { $this->assertSame($d, count($this->ov($adm, "?days=$d")['dailyActiveUsers'])); }
    }

    public function testActiveUsersAndTheDailySeriesFollowTheDocumentedDefinition(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $this->student('a@example.test'); $this->student('b@example.test'); $this->student('c@example.test');
        $this->db->exec('DELETE FROM analytics_events');
        $this->evt('2026-05-03 23:59:59.999', 'a@example.test', 'quiz_viewed');       // just before the window
        $this->evt('2026-05-04 00:00:00.000', 'a@example.test', 'quiz_viewed');       // exactly `from`: in
        $this->evt('2026-05-04 10:00:00', 'a@example.test', 'task_created');
        $this->evt('2026-05-05 09:00:00', 'b@example.test', 'assignment_completed');
        $this->evt('2026-05-06 09:00:00', 'c@example.test', 'login_completed');       // signing in is not activity
        $this->evt('2026-05-06 09:01:00', 'c@example.test', 'xp_awarded');            // a system reward is not activity
        $this->evt('2026-05-07 09:00:00', 'b@example.test', 'community_quiz_published');   // triggered by a moderator
        $this->evt('2026-05-08 09:00:00', 'admin@example.test', 'quiz_viewed');       // an administrator is never counted
        $this->evt('2026-05-11 00:00:00.000', 'b@example.test', 'quiz_started');      // exactly `to`: out
        $this->freezeAt(self::NOW);
        $o = $this->ov($adm);
        $this->assertSame([2, 1], [$o['activeUsers'], $o['signedInUsers']]);
        $this->assertSame([['2026-05-04', 1], ['2026-05-05', 1], ['2026-05-06', 0], ['2026-05-07', 0], ['2026-05-08', 0], ['2026-05-09', 0], ['2026-05-10', 0]], array_map(fn($d) => [$d['date'], $d['activeUsers']], $o['dailyActiveUsers']), 'one row per UTC day, zero-filled');
        $this->assertSame([['assignment_completed', 1], ['community_quiz_published', 1], ['login_completed', 1], ['quiz_viewed', 1], ['task_created', 1], ['xp_awarded', 1]],
            array_map(fn($e) => [$e['event'], $e['count']], $o['events']), 'every student event in the window, by count then name; admin and out-of-window events are absent');
    }

    public function testTheWindowTotalIsADistinctCountNotTheSumOfTheDays(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $this->student('a@example.test'); $this->student('b@example.test');
        $this->db->exec('DELETE FROM analytics_events');
        $this->evt('2026-05-05 08:00:00', 'a@example.test', 'quiz_viewed'); $this->evt('2026-05-05 09:00:00', 'a@example.test', 'task_created');
        $this->evt('2026-05-05 10:00:00', 'b@example.test', 'quiz_viewed'); $this->evt('2026-05-06 10:00:00', 'a@example.test', 'quiz_viewed');
        $this->freezeAt(self::NOW);
        $o = $this->ov($adm);
        $this->assertSame(2, $o['activeUsers'], 'a was active on two days but is one user');
        $this->assertSame([0, 2, 1, 0, 0, 0, 0], array_column($o['dailyActiveUsers'], 'activeUsers'), 'two events by the same student on one day are one active user');
    }

    public function testQuizNumbersComeFromRealSubmittedAttemptsOfStudentsInTheWindow(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $a = $this->student('a@example.test'); $b = $this->student('b@example.test'); $c = $this->student('c@example.test');
        $quiz = $this->publishQuiz($adm);
        $this->takeQuiz($c, $quiz, false);                       // before the window
        $this->freezeAt('2026-05-10 10:00:00');
        $this->takeQuiz($a, $quiz, true); $this->takeQuiz($a, $quiz, false); $this->takeQuiz($c, $quiz, true);
        $this->takeQuiz($b, $quiz, true, false);                 // submitted without answering
        // an administrator is not a student: an attempt stored from before the account became read-only still does not count
        $this->db->exec("UPDATE users SET role = 'student' WHERE email = 'admin@example.test'");
        $this->takeQuiz($adm, $quiz, true);
        $this->db->exec("UPDATE users SET role = 'admin' WHERE email = 'admin@example.test'");
        $this->freezeAt(self::NOW);
        $this->assertSame(['attempts' => 3, 'distinctUsers' => 2, 'averagePercentage' => 66.7, 'emptySubmissions' => 1], $this->ov($adm)['quizzes'], '(100 + 0 + 100) / 3, empty submissions counted apart');
    }

    public function testAssignmentCompletionsAndFocusMinutesAreCountedFromTheirOwnRules(): void
    {
        $this->freezeAt('2026-05-01 09:00:00');
        $adm = $this->admin(); $a = $this->student('a@example.test'); $b = $this->student('b@example.test');
        $asg1 = $this->json($adm->post('/api/admin/assignments', ['title' => 'A1', 'status' => 'published']), 201)['assignment']['id'];
        $asg2 = $this->json($adm->post('/api/admin/assignments', ['title' => 'A2', 'status' => 'published']), 201)['assignment']['id'];
        $this->assertSame(200, $b->put("/api/assignments/$asg2/state", ['status' => 'completed'])->status);   // outside the window
        $old = $this->json($a->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session'];
        $this->freezeAt('2026-05-01 09:25:00');
        $this->assertSame('completed', $this->json($a->post("/api/workspace/focus/{$old['id']}/finish"))['session']['status']);   // outside the window

        $this->freezeAt('2026-05-10 10:00:00');
        foreach (['completed', 'not_started', 'completed'] as $st) { $this->assertSame(200, $a->put("/api/assignments/$asg1/state", ['status' => $st])->status); }
        $this->assertSame(200, $b->put("/api/assignments/$asg1/state", ['status' => 'completed'])->status);
        $this->assertSame(200, $a->put("/api/assignments/$asg2/state", ['status' => 'completed'])->status);
        $f1 = $this->json($a->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session']['id'];
        $this->freezeAt('2026-05-10 10:25:00'); $this->assertSame('completed', $this->json($a->post("/api/workspace/focus/$f1/finish"))['session']['status']);
        $this->freezeAt('2026-05-10 10:30:00'); $f2 = $this->json($b->post('/api/workspace/focus', ['timerType' => 'custom', 'plannedMinutes' => 10]), 201)['session']['id'];
        $this->freezeAt('2026-05-10 10:40:00'); $this->assertSame('completed', $this->json($b->post("/api/workspace/focus/$f2/finish"))['session']['status']);
        $this->freezeAt('2026-05-10 10:41:00'); $f3 = $this->json($a->post('/api/workspace/focus', ['timerType' => 'short_break']), 201)['session']['id'];
        $this->freezeAt('2026-05-10 10:46:00'); $this->assertSame('completed', $this->json($a->post("/api/workspace/focus/$f3/finish"))['session']['status']);   // a break is not focus
        $this->freezeAt('2026-05-10 10:50:00'); $f4 = $this->json($a->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session']['id'];
        $this->freezeAt('2026-05-10 10:55:00'); $this->assertSame('interrupted', $this->json($a->post("/api/workspace/focus/$f4/finish"))['session']['status']);   // ended early
        $this->freezeAt(self::NOW);
        $o = $this->ov($adm);
        $this->assertSame(3, $o['assignments']['completions'], 'a completes A1 (once, however often toggled) and A2, b completes A1; b/A2 happened before the window');
        $this->assertSame(['completedSessions' => 2, 'minutes' => 35], $o['focus'], '1500 s + 600 s = 35 min; the break, the interrupted session and the old session do not count');
    }

    public function testCommunityNumbersUseFirstPublicationCreationAndASnapshotOfPendingReviews(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $cr = $this->student('cr@example.test', 'Creator'); $s = $this->student('s@example.test');
        $q0 = $this->community($adm, $cr);                                          // created and first published before the window
        $this->freezeAt('2026-05-02 10:00:00');
        $this->takeQuiz($s, $q0);
        $this->assertSame(201, $s->post("/api/quizzes/$q0/reports", ['reason' => 'Wrong answer key'])->status);   // before the window

        $this->freezeAt('2026-05-10 09:00:00');
        $q1 = $this->community($adm, $cr);
        $q2 = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId']; $this->json($cr->post("/api/my/quizzes/$q2/submit-for-review"));   // waiting
        $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201);                                                                                       // draft only
        $this->freezeAt('2026-05-10 09:30:00');
        $v2 = $this->sampleQuiz(); $v2['title'] = 'v2';
        $this->json($cr->put("/api/my/quizzes/$q0/draft", ['definition' => $v2])); $this->json($cr->post("/api/my/quizzes/$q0/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$q0/approve", []));   // a revision of an old quiz: not a first publication
        $this->freezeAt('2026-05-10 09:40:00');
        $this->json($cr->put("/api/my/quizzes/$q1/draft", ['definition' => $v2])); $this->json($cr->post("/api/my/quizzes/$q1/submit-for-review"));   // a revision waiting
        $this->freezeAt('2026-05-10 09:45:00');
        $this->takeQuiz($s, $q1);
        $this->assertSame(201, $s->post("/api/quizzes/$q1/reports", ['reason' => 'Offensive text'])->status);
        $this->freezeAt(self::NOW);
        $this->assertSame(['quizzesCreated' => 3, 'quizzesPublished' => 1, 'attempts' => 1, 'reports' => 1, 'pendingReview' => 2], $this->ov($adm)['community'],
            'created: q1,q2 and the draft; published: only q1 (q0 was first published earlier); pending: q2 and the revision of q1');
    }

    public function testAnEmptyWindowIsAllZerosAndNullAverage(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $this->student('a@example.test');
        $this->db->exec('DELETE FROM analytics_events');
        $o = $this->ov($adm, '?days=30');
        $this->assertSame([0, 0, [], 30, 0], [$o['activeUsers'], $o['signedInUsers'], $o['events'], count($o['dailyActiveUsers']), array_sum(array_column($o['dailyActiveUsers'], 'activeUsers'))]);
        $this->assertSame(['attempts' => 0, 'distinctUsers' => 0, 'averagePercentage' => null, 'emptySubmissions' => 0], $o['quizzes']);
        $this->assertSame(['completions' => 0], $o['assignments']);
        $this->assertSame(['completedSessions' => 0, 'minutes' => 0], $o['focus']);
        $this->assertSame(['quizzesCreated' => 0, 'quizzesPublished' => 0, 'attempts' => 0, 'reports' => 0, 'pendingReview' => 0], $o['community']);
    }

    public function testTheOverviewIsAggregateOnly(): void
    {
        $this->freezeAt(self::NOW);
        $adm = $this->admin(); $this->student('a@example.test', 'Ada'); $this->student('b@example.test', 'Ben');
        $this->evt('2026-05-09 09:00:00', 'a@example.test', 'quiz_viewed'); $this->evt('2026-05-09 10:00:00', 'b@example.test', 'task_created');
        $this->freezeAt(self::NOW);
        $res = $adm->get('/api/admin/analytics/overview');
        $o = $this->json($res)['overview'];
        $this->assertSame(['window', 'activeUsers', 'signedInUsers', 'dailyActiveUsers', 'events', 'quizzes', 'assignments', 'focus', 'community'], array_keys($o));
        $this->assertSame(['attempts', 'distinctUsers', 'averagePercentage', 'emptySubmissions'], array_keys($o['quizzes']));
        $this->assertSame(['quizzesCreated', 'quizzesPublished', 'attempts', 'reports', 'pendingReview'], array_keys($o['community']));
        $private = ['example.test', 'Ada', 'Ben', $this->userId('a@example.test'), $this->userId('b@example.test'), $this->userId('admin@example.test'), (string) $this->db->value("SELECT analytics_id FROM users WHERE email = 'a@example.test'")];
        foreach ($private as $p) { $this->assertNotContains($p, $res->body, 'the overview must not identify anyone'); }
    }
}
