<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;

/** Academic content: visibility rules, derived student state, filters, links, admin validation. */
final class AcademicTest extends ApiTestCase
{
    private const UNKNOWN = '00000000-0000-4000-8000-000000000000';

    private function freeze(string $t = '2026-05-01 10:00:00'): void { Clock::freeze(new DateTimeImmutable($t, new DateTimeZone('UTC'))); }

    /** Creates through the admin API and returns the entity object. */
    private function mk(Client $adm, string $entity, array $body, ?string $status = 'published'): array
    {
        if ($status !== null && !in_array($entity, ['subjects', 'topics'], true)) { $body += ['status' => $status]; }
        return $this->json($adm->post("/api/admin/$entity", $body), 201)[rtrim($entity, 's')];
    }

    private function res(Client $adm, string $title, array $extra = []): array
    {
        return $this->mk($adm, 'resources', $extra + ['title' => $title, 'resourceType' => 'link', 'externalUrl' => 'https://example.test/' . rawurlencode($title)]);
    }

    private function group(string $name): string
    {
        $id = Ids::uuidv7(); $now = Clock::db();
        $this->db->exec('INSERT INTO user_groups (id, name, created_at, updated_at) VALUES (?,?,?,?)', [$id, $name, $now, $now]);
        return $id;
    }

    private function join(string $email, string $groupId, string $status = 'active'): void
    {
        $this->db->exec('INSERT INTO group_memberships (id, group_id, user_id, status, joined_at) VALUES (?,?,?,?,?)', [Ids::uuidv7(), $groupId, $this->userId($email), $status, Clock::db()]);
    }

    /** @return list<string> */
    private function ids(Client $c, string $path, string $key): array { $x = array_column($this->json($c->get($path))[$key], 'id'); sort($x); return $x; }

    /** @return list<string> */
    private function titles(Client $c, string $path, string $key): array { return array_column($this->json($c->get($path))[$key], 'title'); }

    private function sorted(string ...$ids): array { sort($ids); return $ids; }

    public function testStudentsSeeOnlyPublishedContentInTheirGroups(): void
    {
        $adm = $this->admin(); $in = $this->student('in@example.test'); $out = $this->student('out@example.test');
        $g = $this->group('Class B'); $this->join('in@example.test', $g);
        $a = $this->mk($adm, 'assignments', ['title' => 'B only', 'groupId' => $g]);
        $plat = $this->mk($adm, 'assignments', ['title' => 'Platform wide', 'groupId' => $g, 'visibility' => 'platform']);
        $open = $this->mk($adm, 'assignments', ['title' => 'No group']);
        $e = $this->mk($adm, 'exams', ['title' => 'B exam', 'examAt' => '2099-01-01T09:00:00Z', 'groupId' => $g]);
        $r = $this->res($adm, 'B resource', ['groupId' => $g]);

        $this->assertSame($this->sorted($a['id'], $plat['id'], $open['id']), $this->ids($in, '/api/assignments', 'assignments'));
        $this->assertSame($this->sorted($plat['id'], $open['id']), $this->ids($out, '/api/assignments', 'assignments'), 'non-members see only platform-wide and ungrouped items');
        foreach ([["/api/assignments/{$a['id']}"], ["/api/exams/{$e['id']}"], ["/api/resources/{$r['id']}"]] as [$path]) {
            $this->assertSame(200, $in->get($path)->status);
            $this->assertSame(404, $out->get($path)->status, "$path must look missing to a non-member");
        }
        $this->assertSame([1, 0], [count($this->json($in->get('/api/exams'))['exams']), count($this->json($out->get('/api/exams'))['exams'])]);
        $this->assertSame([1, 0], [count($this->json($in->get('/api/resources'))['resources']), count($this->json($out->get('/api/resources'))['resources'])]);
        $this->assertSame([3, 2], [$this->json($in->get('/api/dashboard'))['dashboard']['assignments']['total'], $this->json($out->get('/api/dashboard'))['dashboard']['assignments']['total']]);
        $this->assertSame(404, $out->put("/api/assignments/{$a['id']}/state", ['status' => 'completed'])->status, 'state cannot be set on invisible items');

        $this->db->exec("UPDATE group_memberships SET status = 'removed' WHERE user_id = ? AND group_id = ?", [$this->userId('in@example.test'), $g]);
        $this->assertSame(404, $in->get("/api/assignments/{$a['id']}")->status, 'a removed membership loses access immediately');
    }

    public function testDraftAndArchivedContentIsHiddenAndRepublishingRestoresIt(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $d = $this->mk($adm, 'assignments', ['title' => 'Draft'], 'draft');
        $ar = $this->mk($adm, 'assignments', ['title' => 'Archived'], 'archived');
        $de = $this->mk($adm, 'exams', ['title' => 'Draft exam', 'examAt' => '2099-01-01T00:00:00Z'], 'draft');
        $dr = $this->res($adm, 'Draft res', ['status' => 'draft']);
        $live = $this->mk($adm, 'assignments', ['title' => 'Live']);
        $this->assertSame([$live['id']], $this->ids($stu, '/api/assignments', 'assignments'));
        foreach (["/api/assignments/{$d['id']}", "/api/assignments/{$ar['id']}", "/api/exams/{$de['id']}", "/api/resources/{$dr['id']}"] as $p) { $this->assertSame(404, $stu->get($p)->status, $p); }
        $this->assertSame(404, $stu->put("/api/assignments/{$d['id']}/state", ['status' => 'completed'])->status);
        $this->assertSame([0, 0], [count($this->json($stu->get('/api/exams'))['exams']), count($this->json($stu->get('/api/resources'))['resources'])]);

        $this->assertSame(200, $adm->patch("/api/admin/assignments/{$live['id']}", ['status' => 'archived'])->status);
        $this->assertSame(404, $stu->get("/api/assignments/{$live['id']}")->status, 'archiving hides it at once');
        $this->assertSame(200, $adm->patch("/api/admin/assignments/{$live['id']}", ['status' => 'published'])->status);
        $this->assertSame(200, $stu->get("/api/assignments/{$live['id']}")->status);
        $this->assertSame(400, $adm->patch("/api/admin/assignments/{$live['id']}", ['status' => 'deleted'])->status);
    }

    public function testAssignmentFiltersAndPagination(): void
    {
        $this->freeze();
        $adm = $this->admin(); $stu = $this->student();
        $ids = [];
        foreach ([1, 2, 3, 4, 5] as $n) { $ids["A$n"] = $this->mk($adm, 'assignments', ['title' => "A$n", 'dueAt' => "2026-06-0{$n}T12:00:00Z"])['id']; }
        $ids['NoDue'] = $this->mk($adm, 'assignments', ['title' => 'NoDue'])['id'];
        foreach (['A1', 'A2'] as $t) { $this->assertSame(200, $stu->put("/api/assignments/{$ids[$t]}/state", ['status' => 'completed'])->status); }

        $this->assertSame(['A1', 'A2', 'A3', 'A4', 'A5', 'NoDue'], $this->titles($stu, '/api/assignments', 'assignments'), 'by due date, items without one last');
        $p1 = $this->json($stu->get('/api/assignments?pageSize=4&page=1')); $p2 = $this->json($stu->get('/api/assignments?pageSize=4&page=2'));
        $this->assertSame([6, 4, 2, ['A1', 'A2', 'A3', 'A4'], ['A5', 'NoDue']], [$p1['total'], count($p1['assignments']), count($p2['assignments']), array_column($p1['assignments'], 'title'), array_column($p2['assignments'], 'title')]);
        $this->assertSame(0, count($this->json($stu->get('/api/assignments?pageSize=4&page=3'))['assignments']), 'past the end is empty, not an error');
        $open = $this->json($stu->get('/api/assignments?filter=open')); $done = $this->json($stu->get('/api/assignments?filter=completed&pageSize=1&page=2'));
        $this->assertSame([4, ['A3', 'A4', 'A5', 'NoDue']], [$open['total'], array_column($open['assignments'], 'title')]);
        $this->assertSame([2, ['A2']], [$done['total'], array_column($done['assignments'], 'title')], 'filters and paging combine');
        foreach (['filter=nope', 'page=0', 'pageSize=0', 'pageSize=101', 'page=x', 'sort=title'] as $bad) { $this->assertSame(400, $stu->get("/api/assignments?$bad")->status, $bad); }
    }

    public function testDerivedAssignmentStatesFollowTheClock(): void
    {
        $this->freeze('2026-05-01 10:00:00');
        $adm = $this->admin(); $stu = $this->student('derived@example.test');
        $mk = fn(string $t, array $x) => $this->mk($adm, 'assignments', ['title' => $t] + $x)['id'];
        $id = [
            'overdue' => $mk('overdue', ['dueAt' => '2026-04-30T09:00:00Z']),
            'upcoming' => $mk('upcoming', ['assignedAt' => '2026-06-01T00:00:00Z', 'dueAt' => '2026-06-10T00:00:00Z']),
            'available' => $mk('available', ['assignedAt' => '2026-04-01T00:00:00Z', 'dueAt' => '2026-05-10T00:00:00Z']),
            'progress' => $mk('progress', ['dueAt' => '2026-05-10T00:00:00Z']),
        ];
        $this->assertSame(200, $stu->put("/api/assignments/{$id['progress']}/state", ['status' => 'in_progress'])->status);
        $states = fn() => array_column($this->json($stu->get('/api/assignments?pageSize=100'))['assignments'], 'state', 'title');
        $this->assertSame(['overdue' => 'overdue', 'available' => 'available', 'progress' => 'in_progress', 'upcoming' => 'upcoming'], $states());

        $r = $this->json($stu->put("/api/assignments/{$id['overdue']}/state", ['status' => 'completed']))['assignment'];
        $this->assertSame(['completed', 'completed'], [$r['state'], $r['myStatus']], 'completing beats overdue');
        $this->assertTrue($r['completedAt'] !== null);
        $r = $this->json($stu->put("/api/assignments/{$id['overdue']}/state", ['status' => 'not_started']))['assignment'];
        $this->assertSame(['overdue', null], [$r['state'], $r['completedAt']], 'reverting restores the derived state and clears completedAt');

        $this->freeze('2026-05-11 00:00:00');
        $s = $states();
        $this->assertSame(['overdue', 'overdue', 'upcoming'], [$s['available'], $s['progress'], $s['upcoming']], 'the deadline passing changes the state with no write');
        $this->freeze('2026-06-02 00:00:00');
        $this->assertSame(200, $stu->login('derived@example.test')->status, 'the 14-day idle session expired while the clock jumped');
        $this->assertSame('available', $states()['upcoming'], 'assignedAt passing makes it available');
        $other = $this->student();
        $this->assertSame('overdue', array_column($this->json($other->get('/api/assignments?pageSize=100'))['assignments'], 'state', 'title')['progress'], "another student's progress is never mine");
    }

    public function testAssignmentEventsAreRecordedOnceNoMatterHowOftenStateIsSet(): void
    {
        $adm = $this->admin(); $a = $this->student('ev-a@example.test'); $b = $this->student('ev-b@example.test');
        $id = $this->mk($adm, 'assignments', ['title' => 'T'])['id'];
        $ev = fn(string $n) => $this->count('SELECT COUNT(*) FROM analytics_events WHERE event_name = ?', [$n]);
        foreach (['in_progress', 'in_progress', 'completed', 'completed', 'not_started', 'completed'] as $s) { $this->assertSame(200, $a->put("/api/assignments/$id/state", ['status' => $s])->status); }
        $this->assertSame([1, 1], [$ev('assignment_started'), $ev('assignment_completed')], 'idempotent per user and assignment, also after revert and re-complete');
        $b->put("/api/assignments/$id/state", ['status' => 'completed']);
        $this->assertSame([2, 2], [$ev('assignment_started'), $ev('assignment_completed')], 'each student counts once');
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'assignment_completed' AND user_id IS NULL"));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM assignment_user_states WHERE user_id = ?', [$this->userId('ev-a@example.test')]), 'one state row per user and assignment');
        $this->assertSame(400, $a->put("/api/assignments/$id/state", ['status' => 'done'])->status);
        $this->assertSame(400, $a->put("/api/assignments/$id/state", ['status' => 'completed', 'userId' => 'x'])->status);
        $this->assertSame(400, $a->put("/api/assignments/$id/state", [])->status);
    }

    public function testExamWindowsAndDaysRemaining(): void
    {
        $this->freeze('2026-05-01 10:00:00');
        $adm = $this->admin(); $stu = $this->student();
        foreach (['past' => '2026-04-28T10:00:00Z', 'now' => '2026-05-01T10:00:00Z', 'soon' => '2026-05-02T22:00:00Z', 'far' => '2026-06-01T10:00:00Z'] as $t => $at) { $this->mk($adm, 'exams', ['title' => $t, 'examAt' => $at]); }
        $up = $this->json($stu->get('/api/exams'))['exams'];
        $this->assertSame(['now', 'soon', 'far'], array_column($up, 'title'), 'default is upcoming and includes an exam starting exactly now');
        $this->assertSame([0, 1, 31], array_column($up, 'daysRemaining'));
        $this->assertSame([false, false, false], array_column($up, 'past'));
        $past = $this->json($stu->get('/api/exams?when=past'))['exams'];
        $this->assertSame([['past'], [null], [true]], [array_column($past, 'title'), array_column($past, 'daysRemaining'), array_column($past, 'past')]);
        $this->assertSame(['past', 'now', 'soon', 'far'], array_column($this->json($stu->get('/api/exams?when=all'))['exams'], 'title'));
        $this->assertSame(400, $stu->get('/api/exams?when=never')->status);
        $this->assertSame(400, $adm->post('/api/admin/exams', ['title' => 'x', 'examAt' => '2026-06-01T10:00:00Z', 'durationMinutes' => 0])->status);
        for ($i = 0; $i < 3; $i++) { $this->mk($adm, 'exams', ['title' => "later$i", 'examAt' => '2026-07-0' . ($i + 1) . 'T10:00:00Z']); }
        $this->assertSame(['now', 'soon', 'far'], array_column($this->json($stu->get('/api/dashboard'))['dashboard']['exams'], 'title'), 'the dashboard shows only the next three');
    }

    public function testResourceFiltersAndEscapedSearch(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $s1 = $this->json($adm->post('/api/admin/subjects', ['name' => 'Networks']), 201)['subject']['id'];
        $s2 = $this->json($adm->post('/api/admin/subjects', ['name' => 'Databases']), 201)['subject']['id'];
        $this->res($adm, 'Intro slides', ['resourceType' => 'presentation', 'subjectId' => $s1]);
        $this->mk($adm, 'resources', ['title' => 'Cheat sheet', 'resourceType' => 'text', 'subjectId' => $s1, 'description' => 'inline text']);
        $this->res($adm, 'Spec PDF', ['resourceType' => 'pdf', 'subjectId' => $s2]);
        $this->res($adm, '100% pure');
        $this->res($adm, '1000 things');
        $this->res($adm, 'a_b');
        $this->res($adm, 'axb');
        $t = fn(string $qs) => $this->titles($stu, '/api/resources' . $qs, 'resources');
        $this->assertSame(['Cheat sheet', 'Intro slides'], (function () use ($t, $s1) { $x = $t("?subjectId=$s1"); sort($x); return $x; })());
        $this->assertSame(['Spec PDF'], $t('?type=pdf'));
        $this->assertSame(['Intro slides'], $t('?q=SLIDES'), 'search is case-insensitive');
        $this->assertSame(['100% pure'], $t('?q=' . rawurlencode('100%')), 'a literal % is not a wildcard');
        $this->assertSame(['a_b'], $t('?q=a_b'), 'a literal _ is not a wildcard');
        $this->assertSame([], $t("?subjectId=$s2&type=presentation"));
        $this->assertSame(['Spec PDF'], $t("?subjectId=$s2&type=pdf"));
        foreach (['type=exe', 'subjectId=x', 'q=' . str_repeat('a', 101), 'x=1'] as $bad) { $this->assertSame(400, $stu->get("/api/resources?$bad")->status, $bad); }
        $text = $this->json($stu->get('/api/resources?type=text'))['resources'][0];
        $this->assertSame([null, 'inline text'], [$text['externalUrl'], $text['description']], 'a text resource carries its content, not a link');
    }

    public function testReplacingLinksIsAtomicAndStudentsOnlySeeWhatTheyCanOpen(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $a = $this->mk($adm, 'assignments', ['title' => 'Linked']);
        $r1 = $this->res($adm, 'R1'); $r2 = $this->res($adm, 'R2'); $rd = $this->res($adm, 'RDraft', ['status' => 'draft']);
        $q1 = $this->publishQuiz($adm);
        $qd = $this->json($adm->post('/api/admin/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];   // never published
        $put = fn(array $b) => $adm->put("/api/admin/assignments/{$a['id']}/links", $b);
        $detail = fn() => $this->json($stu->get("/api/assignments/{$a['id']}"))['assignment'];
        $n = fn(string $t) => $this->count("SELECT COUNT(*) FROM $t WHERE assignment_id = ?", [$a['id']]);

        $this->assertSame(200, $put(['resourceIds' => [$r1['id'], $r2['id'], $rd['id'], $r1['id']], 'quizIds' => [$q1, $qd]])->status);
        $this->assertSame([3, 2], [$n('resource_assignments'), $n('assignment_quizzes')], 'duplicates collapse');
        $d = $detail();
        $this->assertSame(['R1', 'R2'], array_column($d['resources'], 'title'), 'a draft resource is not shown');
        $this->assertSame([$q1], array_column($d['quizzes'], 'id'), 'an unpublished quiz is not shown');

        $this->assertSame(200, $put(['resourceIds' => [$r2['id']]])->status);
        $this->assertSame([1, 2], [$n('resource_assignments'), $n('assignment_quizzes')], 'an absent key is left untouched');
        $this->assertSame(200, $put(['quizIds' => []])->status);
        $this->assertSame([1, 0], [$n('resource_assignments'), $n('assignment_quizzes')], 'an empty list clears that set');

        $this->assertSame(400, $put(['resourceIds' => [$r1['id']], 'quizIds' => [self::UNKNOWN]])->status);
        $this->assertSame([$r2['id']], array_column($this->db->all('SELECT resource_id FROM resource_assignments WHERE assignment_id = ?', [$a['id']]), 'resource_id'), 'a failed request changes nothing (rolled back)');
        foreach ([[], ['resourceIds' => null], ['resourceIds' => 'x'], ['resourceIds' => [1]], ['resourceIds' => ['not-a-uuid']], ['resourceIds' => ['a' => $r1['id']]], ['assignmentIds' => []], ['foo' => []], ['resourceIds' => array_map(fn() => Ids::uuidv7(), range(1, 201))]] as $bad) {
            $this->assertSame(400, $put($bad)->status, json_encode($bad));
        }
        $this->assertSame(404, $adm->put('/api/admin/assignments/' . self::UNKNOWN . '/links', ['resourceIds' => []])->status);
        $this->assertTrue($this->count("SELECT COUNT(*) FROM audit_log WHERE action = 'assignments.links_changed' AND entity_id = ?", [$a['id']]) >= 1, 'link changes are audited');

        $e = $this->mk($adm, 'exams', ['title' => 'Exam', 'examAt' => '2099-01-01T00:00:00Z']);
        $this->assertSame(200, $adm->put("/api/admin/exams/{$e['id']}/links", ['resourceIds' => [$r1['id']], 'assignmentIds' => [$a['id']], 'quizIds' => [$q1]])->status);
        $ed = $this->json($stu->get("/api/exams/{$e['id']}"))['exam'];
        $this->assertSame([['R1'], ['Linked'], [$q1]], [array_column($ed['resources'], 'title'), array_column($ed['assignments'], 'title'), array_column($ed['quizzes'], 'id')]);
        $rd2 = $this->json($stu->get("/api/resources/{$r1['id']}"))['resource'];
        $this->assertSame([['Exam']], [array_column($rd2['exams'], 'title')], 'the link is visible from the resource side too');
    }

    public function testAdminEndpointsRejectAnonymousAndStudents(): void
    {
        $adm = $this->admin(); $stu = $this->student(); $anon = $this->client();
        $id = $this->mk($adm, 'assignments', ['title' => 'X'])['id'];
        $routes = [];
        foreach (['subjects', 'topics', 'assignments', 'exams', 'resources'] as $e) { $routes[] = ['GET', "/api/admin/$e"]; $routes[] = ['POST', "/api/admin/$e"]; $routes[] = ['PATCH', "/api/admin/$e/$id"]; }
        $routes[] = ['PUT', "/api/admin/assignments/$id/links"]; $routes[] = ['PUT', "/api/admin/exams/$id/links"];
        foreach ($routes as [$m, $p]) {
            $body = $m === 'GET' ? null : ['title' => 'x'];
            $this->assertSame(401, $anon->call($m, $p, $body)->status, "anon $m $p");
            $this->assertSame(403, $stu->call($m, $p, $body)->status, "student $m $p");
        }
        $this->assertSame(['X'], array_column($this->json($adm->get('/api/admin/assignments'))['assignments'], 'title'), 'the admin still gets through');
        foreach ([['GET', '/api/dashboard'], ['GET', '/api/subjects'], ['GET', '/api/assignments'], ['GET', "/api/assignments/$id"], ['PUT', "/api/assignments/$id/state"], ['GET', '/api/exams'], ['GET', "/api/exams/$id"], ['GET', '/api/resources'], ['GET', "/api/resources/$id"]] as [$m, $p]) {
            $this->assertSame(401, $anon->call($m, $p, $m === 'PUT' ? ['status' => 'completed'] : null)->status, "anon $m $p");
        }
        $this->assertSame(400, $stu->get('/api/assignments/not-a-uuid')->status, 'a malformed id is a 400');
        $this->assertSame(404, $stu->get('/api/assignments/' . self::UNKNOWN)->status);
    }

    public function testUnsafeUrlsAndUnknownFieldsAreRejected(): void
    {
        $adm = $this->admin();
        foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,<script>1</script>', 'vbscript:x', 'ftp://example.test/f', 'file:///etc/passwd', '//example.test/x', 'not a url', 'https://exa mple.test', 'http://', 'https://example.test/' . str_repeat('a', 2050)] as $bad) {
            $this->assertSame(400, $adm->post('/api/admin/resources', ['title' => 'U', 'resourceType' => 'link', 'externalUrl' => $bad])->status, $bad);
            $this->assertSame(400, $adm->post('/api/admin/resources', ['title' => 'U', 'resourceType' => 'text', 'externalUrl' => $bad])->status, "$bad on a text resource");
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM resources'));
        $ok = $this->res($adm, 'Fine', ['externalUrl' => 'HTTPS://EXAMPLE.test/ok?a=1']);
        $this->assertSame(400, $adm->patch("/api/admin/resources/{$ok['id']}", ['externalUrl' => 'javascript:alert(1)'])->status);
        $this->assertSame('HTTPS://EXAMPLE.test/ok?a=1', $this->db->value('SELECT external_url FROM resources WHERE id = ?', [$ok['id']]), 'unchanged after a rejected patch');
        $this->assertSame(400, $adm->post('/api/admin/resources', ['title' => 'No link', 'resourceType' => 'pdf'])->status, 'a non-text resource needs a link');
        $this->assertSame(201, $adm->post('/api/admin/resources', ['title' => 'Text', 'resourceType' => 'text'])->status);
        $this->assertSame(400, $adm->post('/api/admin/resources', ['title' => 'T', 'resourceType' => 'exe', 'externalUrl' => 'https://example.test'])->status);

        $r = $this->json($adm->post('/api/admin/assignments', ['title' => 'T', 'createdBy' => $this->userId('admin@example.test'), 'id' => self::UNKNOWN]), 400);
        $this->assertSame(['createdBy', 'id'], array_column($r['error']['details'], 'field'), 'ownership and ids cannot be set by the client');
        foreach ([['subjectId' => self::UNKNOWN], ['topicId' => self::UNKNOWN], ['groupId' => self::UNKNOWN], ['dueAt' => 'next friday'], ['dueAt' => 'tomorrow'], ['dueAt' => '2026-13-45T00:00:00Z'], ['title' => ''], ['title' => str_repeat('x', 201)]] as $bad) {
            $this->assertSame(400, $adm->post('/api/admin/assignments', $bad + ['title' => 'T'])->status, json_encode($bad));
        }
        $this->assertSame(400, $adm->post('/api/admin/topics', ['name' => 'T', 'subjectId' => self::UNKNOWN])->status);
    }

    public function testExplicitNullClearsNullableFieldsWhileAbsentLeavesThemAlone(): void
    {
        $this->freeze();
        $adm = $this->admin();
        $s = $this->json($adm->post('/api/admin/subjects', ['name' => 'S']), 201)['subject']['id'];
        $t = $this->json($adm->post('/api/admin/topics', ['name' => 'T', 'subjectId' => $s]), 201)['topic']['id'];
        $a = $this->mk($adm, 'assignments', ['title' => 'A', 'description' => 'd', 'subjectId' => $s, 'topicId' => $t, 'dueAt' => '2026-06-01T12:00:00Z']);
        $get = fn() => $this->json($adm->get('/api/admin/assignments'))['assignments'][0];
        $this->assertSame(200, $adm->patch("/api/admin/assignments/{$a['id']}", ['title' => 'A2'])->status);
        $x = $get();
        $this->assertSame(['A2', 'd', $s, $t], [$x['title'], $x['description'], $x['subjectId'], $x['topicId']]);
        $this->assertTrue($x['dueAt'] !== null, 'an absent key leaves dueAt alone');

        $this->assertSame(200, $adm->patch("/api/admin/assignments/{$a['id']}", ['dueAt' => null])->status);
        $x = $get();
        $this->assertSame([null, 'd', $t], [$x['dueAt'], $x['description'], $x['topicId']], 'only the nulled field is cleared');
        $this->assertSame(200, $adm->patch("/api/admin/assignments/{$a['id']}", ['topicId' => null, 'description' => null])->status);
        $x = $get();
        $this->assertSame([null, null, $s], [$x['topicId'], $x['description'], $x['subjectId']]);

        $r = $this->json($adm->patch("/api/admin/assignments/{$a['id']}", ['title' => null]), 400);
        $this->assertSame('Nothing to update.', $r['error']['details'][0]['message'], 'null on a non-nullable field means "not provided"');
        $this->assertSame('A2', $get()['title']);
        $this->assertSame(200, $adm->patch("/api/admin/assignments/{$a['id']}", ['status' => null, 'title' => 'A3'])->status);
        $this->assertSame(['A3', 'published'], [$get()['title'], $get()['status']], 'a null enum is ignored, never written');

        $e = $this->mk($adm, 'exams', ['title' => 'E', 'examAt' => '2026-06-01T10:00:00Z', 'durationMinutes' => 90]);
        $this->assertSame(200, $adm->patch("/api/admin/exams/{$e['id']}", ['durationMinutes' => null])->status);
        $ex = $this->json($adm->get('/api/admin/exams'))['exams'][0];
        $this->assertSame([null, '2026-06-01T10:00:00.000Z'], [$ex['durationMinutes'], $ex['examAt']], 'examAt is required and cannot be cleared');
        $this->assertSame(400, $adm->patch("/api/admin/exams/{$e['id']}", ['examAt' => null])->status);
    }

    public function testInvalidResourceChangesAreA400NotA500(): void
    {
        $adm = $this->admin();
        $link = $this->res($adm, 'Link'); $text = $this->mk($adm, 'resources', ['title' => 'Txt', 'resourceType' => 'text']);
        $r = $this->json($adm->patch("/api/admin/resources/{$link['id']}", ['externalUrl' => null]), 400);
        $this->assertSame('externalUrl', $r['error']['details'][0]['field']);
        $this->assertSame(400, $adm->patch("/api/admin/resources/{$text['id']}", ['resourceType' => 'pdf'])->status, 'a text resource cannot become a pdf without a link');
        $this->assertSame(200, $adm->patch("/api/admin/resources/{$text['id']}", ['resourceType' => 'pdf', 'externalUrl' => 'https://example.test/a.pdf'])->status);
        $this->assertSame(200, $adm->patch("/api/admin/resources/{$link['id']}", ['resourceType' => 'text', 'externalUrl' => null])->status, 'converting to text may drop the link');
        $this->assertSame('https://example.test/Link', $this->res($adm, 'Link2', ['externalUrl' => 'https://example.test/Link'])['externalUrl']);
        $this->assertSame(['pdf', 'https://example.test/a.pdf'], array_values((array) $this->db->one('SELECT resource_type, external_url FROM resources WHERE id = ?', [$text['id']])));
    }

    public function testDuplicateNamesAreAConflictNotAServerError(): void
    {
        $adm = $this->admin();
        $s = $this->json($adm->post('/api/admin/subjects', ['name' => 'Math']), 201)['subject']['id'];
        $this->assertSame('ALREADY_EXISTS', $this->json($adm->post('/api/admin/subjects', ['name' => 'math']), 409)['error']['code'], 'case-insensitive collation');
        $other = $this->json($adm->post('/api/admin/subjects', ['name' => 'Physics']), 201)['subject']['id'];
        $this->assertSame(409, $adm->patch("/api/admin/subjects/$other", ['name' => 'Math'])->status);
        $this->assertSame(201, $adm->post('/api/admin/topics', ['name' => 'Algebra', 'subjectId' => $s])->status);
        $this->assertSame(409, $adm->post('/api/admin/topics', ['name' => 'Algebra', 'subjectId' => $s])->status);
        $this->assertSame(201, $adm->post('/api/admin/topics', ['name' => 'Algebra', 'subjectId' => $other])->status, 'the same topic name under another subject is fine');
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM subjects'));
    }

    public function testSubjectsListNestsActiveTopicsOnly(): void
    {
        $adm = $this->admin(); $stu = $this->student();
        $s = $this->json($adm->post('/api/admin/subjects', ['name' => 'Biology']), 201)['subject']['id'];
        $old = $this->json($adm->post('/api/admin/subjects', ['name' => 'Old']), 201)['subject']['id'];
        $t1 = $this->json($adm->post('/api/admin/topics', ['name' => 'Cells', 'subjectId' => $s]), 201)['topic']['id'];
        $t2 = $this->json($adm->post('/api/admin/topics', ['name' => 'Genes', 'subjectId' => $s]), 201)['topic']['id'];
        $adm->patch("/api/admin/topics/$t2", ['status' => 'archived']); $adm->patch("/api/admin/subjects/$old", ['status' => 'archived']);
        $list = $this->json($stu->get('/api/subjects'))['subjects'];
        $this->assertSame(['Biology'], array_column($list, 'name'));
        $this->assertSame([['id' => $t1, 'name' => 'Cells']], $list[0]['topics']);
    }

    public function testDashboardSummarisesWhatMattersForThisStudent(): void
    {
        $adm = $this->admin(); $stu = $this->student(); $other = $this->student();
        $ids = [];
        foreach (['A', 'B', 'C'] as $t) { $ids[$t] = $this->mk($adm, 'assignments', ['title' => $t, 'dueAt' => '2099-01-0' . (ord($t) - 64) . 'T00:00:00Z'])['id']; }
        $this->mk($adm, 'assignments', ['title' => 'Hidden draft'], 'draft');
        $stu->put("/api/assignments/{$ids['A']}/state", ['status' => 'completed']);
        $q1 = $this->publishQuiz($adm); $q2 = $this->publishQuiz($adm);
        $att = $this->json($stu->post("/api/quizzes/$q1/attempts"), 201)['attempt']['attemptId'];
        $this->json($stu->post("/api/attempts/$att/submit"));
        $open = $this->json($stu->post("/api/quizzes/$q2/attempts"), 201)['attempt']['attemptId'];

        $d = $this->json($stu->get('/api/dashboard'))['dashboard'];
        $this->assertSame([3, 1, ['B', 'C']], [$d['assignments']['total'], $d['assignments']['completed'], array_column($d['assignments']['open'], 'title')]);
        $this->assertSame([[$open, $q2]], array_map(fn($x) => [$x['attemptId'], $x['quizId']], $d['openAttempts']));
        $this->assertSame([[$att, 0.0]], array_map(fn($x) => [$x['attemptId'], $x['percentage']], $d['recentResults']));
        $this->assertSame(['assignments', 'exams', 'openAttempts', 'recentResults'], array_keys($d));
        $o = $this->json($other->get('/api/dashboard'))['dashboard'];
        $this->assertSame([3, 0, [], []], [$o['assignments']['total'], $o['assignments']['completed'], $o['openAttempts'], $o['recentResults']], 'nothing of the first student leaks');
    }

    public function testViewingContentRecordsEventsAndAdminActionsAreAudited(): void
    {
        $this->freeze();
        $adm = $this->admin(); $stu = $this->student();
        $a = $this->json($adm->post('/api/admin/assignments', ['title' => 'Aud']), 201)['assignment'];
        $this->assertSame(200, $adm->patch("/api/admin/assignments/{$a['id']}", ['status' => 'published'])->status);
        $this->assertSame('2026-05-01T10:00:00.000Z', $this->json($adm->get('/api/admin/assignments?status=published'))['assignments'][0]['assignedAt'], 'publishing stamps assignedAt');
        $rows = $this->db->all("SELECT action, metadata FROM audit_log WHERE entity_id = ? ORDER BY created_at, id", [$a['id']]);
        $this->assertSame(['assignments.created', 'assignments.updated'], array_column($rows, 'action'));
        $this->assertSame(['from' => 'draft', 'to' => 'published'], json_decode($rows[1]['metadata'], true)['status']);

        $e = $this->mk($adm, 'exams', ['title' => 'E', 'examAt' => '2099-01-01T00:00:00Z']); $r = $this->res($adm, 'R', ['resourceType' => 'pdf']);
        $stu->get("/api/assignments/{$a['id']}"); $stu->get("/api/assignments/{$a['id']}"); $stu->get("/api/exams/{$e['id']}"); $stu->get("/api/resources/{$r['id']}");
        $ev = fn(string $n) => $this->count('SELECT COUNT(*) FROM analytics_events WHERE event_name = ?', [$n]);
        $this->assertSame([2, 1, 1], [$ev('assignment_viewed'), $ev('exam_viewed'), $ev('resource_viewed')], 'every view is an event');
        $this->assertSame('pdf', json_decode((string) $this->db->value("SELECT metadata FROM analytics_events WHERE event_name = 'resource_viewed'"), true)['type']);
        $stu->get('/api/assignments/' . self::UNKNOWN);
        $this->assertSame(2, $ev('assignment_viewed'), 'a failed lookup creates no misleading event');
    }

    public function testAdminListsFilterByStatusAndSearchLiterally(): void
    {
        $adm = $this->admin();
        $this->mk($adm, 'assignments', ['title' => '100% done'], 'draft'); $this->mk($adm, 'assignments', ['title' => '1000 done']); $this->mk($adm, 'assignments', ['title' => 'Old'], 'archived');
        $t = fn(string $qs) => $this->titles($adm, '/api/admin/assignments' . $qs, 'assignments');
        $this->assertSame(3, count($t('')), 'admins see every status');
        $this->assertSame(['100% done'], $t('?status=draft'));
        $this->assertSame(['100% done'], $t('?q=' . rawurlencode('100%')));
        $this->assertSame([], $t('?status=nonsense'));
        $this->assertSame(400, $adm->get('/api/admin/assignments?bogus=1')->status);
    }
}
