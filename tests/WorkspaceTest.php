<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;

/** Tasks, notes, goals, focus and progress: privacy, rules, server-measured time, links to learning content. */
final class WorkspaceTest extends ApiTestCase
{
    private const UNKNOWN = '00000000-0000-4000-8000-000000000000';

    private function task(Client $c, array $b, int $status = 201): array { return $this->json($c->post('/api/workspace/tasks', $b), $status)['task'] ?? []; }

    private function content(Client $adm, string $entity, array $b): array
    {
        return $this->json($adm->post("/api/admin/$entity", $b + ($entity === 'resources' ? ['resourceType' => 'link', 'externalUrl' => 'https://example.test/r'] : []) + ['status' => 'published']), 201)[rtrim($entity, 's')];
    }

    public function testTasksCrudFiltersAndCompletionRules(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $s = $this->student('t@example.test');
        $over = $this->task($s, ['title' => 'Overdue', 'dueAt' => '2026-04-30T09:00:00Z', 'priority' => 'high']);
        $week = $this->task($s, ['title' => 'This week', 'dueAt' => '2026-05-04T09:00:00Z', 'description' => 'd']);
        $none = $this->task($s, ['title' => 'No date']);
        $this->assertSame([true, false, false], [$over['overdue'], $week['overdue'], $none['overdue']]);
        $titles = fn(string $qs) => array_column($this->json($s->get('/api/workspace/tasks' . $qs))['tasks'], 'title');
        $this->assertSame(['Overdue', 'This week', 'No date'], $titles(''), 'by due date, undated last');
        $this->assertSame(['Overdue'], $titles('?due=overdue'));
        $this->assertSame(['This week'], $titles('?due=week'));

        $done = $this->json($s->patch("/api/workspace/tasks/{$week['id']}", ['status' => 'completed']))['task'];
        $this->assertSame(['completed', '2026-05-01T10:00:00.000Z'], [$done['status'], $done['completedAt']]);
        $this->assertSame(['Overdue', 'No date'], $titles('?status=open'));
        $this->assertSame(['This week'], $titles('?status=completed'));
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'task_completed'"));
        $reopen = $this->json($s->patch("/api/workspace/tasks/{$week['id']}", ['status' => 'pending']))['task'];
        $this->assertSame([null, 'pending'], [$reopen['completedAt'], $reopen['status']]);
        $s->patch("/api/workspace/tasks/{$week['id']}", ['status' => 'completed']);
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'task_completed'"), 'reopen + complete again is still one event');

        $cleared = $this->json($s->patch("/api/workspace/tasks/{$over['id']}", ['dueAt' => null, 'description' => null, 'title' => 'Renamed']))['task'];
        $this->assertSame([null, 'Renamed', false], [$cleared['dueAt'], $cleared['title'], $cleared['overdue']]);
        $this->assertSame(204, $s->delete("/api/workspace/tasks/{$none['id']}")->status);
        $this->assertSame(2, $this->json($s->get('/api/workspace/tasks'))['total']);
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'task_created' AND entity_id = ?", [$none['id']]));
    }

    public function testTaskValidation(): void
    {
        $s = $this->student();
        foreach ([['title' => ''], ['title' => str_repeat('x', 201)], ['title' => 'T', 'priority' => 'urgent'], ['title' => 'T', 'dueAt' => 'next friday'], ['title' => 'T', 'userId' => self::UNKNOWN], ['title' => 'T', 'completedAt' => '2026-01-01T00:00:00Z'], ['title' => 'T', 'status' => 'completed'],
                 ['title' => 'T', 'sourceType' => 'assignment'], ['title' => 'T', 'sourceType' => 'manual', 'sourceId' => self::UNKNOWN], ['title' => 'T', 'sourceType' => 'assignment', 'sourceId' => self::UNKNOWN], ['title' => 'T', 'sourceType' => 'exe', 'sourceId' => self::UNKNOWN], []] as $bad) {
            $this->assertSame(400, $s->post('/api/workspace/tasks', $bad)->status, json_encode($bad));
        }
        $t = $this->task($s, ['title' => 'ok']);
        foreach ([['status' => 'done'], ['completedAt' => '2026-01-01T00:00:00Z'], [], ['dueAt' => 'soon']] as $bad) { $this->assertSame(400, $s->patch("/api/workspace/tasks/{$t['id']}", $bad)->status, json_encode($bad)); }
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM tasks WHERE completed_at IS NOT NULL"), 'a client cannot stamp completion');
        $this->assertSame(400, $s->get('/api/workspace/tasks?status=bogus')->status);
        $this->assertSame(400, $s->get('/api/workspace/tasks?pageSize=500')->status);
    }

    public function testStudentsCanNeverTouchEachOthersWorkspaceNotEvenAdmins(): void
    {
        $a = $this->student('a@example.test'); $b = $this->student('b@example.test'); $adm = $this->admin();
        $t = $this->task($a, ['title' => 'secret task']);
        $n = $this->json($a->post('/api/workspace/notes', ['title' => 'secret note', 'content' => 'x']), 201)['note'];
        $g = $this->json($a->post('/api/workspace/goals', ['title' => 'secret goal', 'targetValue' => 5]), 201)['goal'];
        $f = $this->json($a->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session'];
        foreach ([$b, $adm] as $other) {
            $this->assertSame(404, $other->patch("/api/workspace/tasks/{$t['id']}", ['title' => 'x'])->status);
            $this->assertSame(404, $other->delete("/api/workspace/tasks/{$t['id']}")->status);
            $this->assertSame(404, $other->get("/api/workspace/notes/{$n['id']}")->status);
            $this->assertSame(404, $other->patch("/api/workspace/notes/{$n['id']}", ['title' => 'x'])->status);
            $this->assertSame(404, $other->delete("/api/workspace/notes/{$n['id']}")->status);
            $this->assertSame(404, $other->patch("/api/workspace/goals/{$g['id']}", ['title' => 'x'])->status);
            $this->assertSame(404, $other->delete("/api/workspace/goals/{$g['id']}")->status);
            foreach (['pause', 'resume', 'finish', 'cancel'] as $act) { $this->assertSame(404, $other->post("/api/workspace/focus/{$f['id']}/$act")->status, $act); }
            $this->assertSame([0, 0, 0, null], [$this->json($other->get('/api/workspace/tasks'))['total'], $this->json($other->get('/api/workspace/notes'))['total'], count($this->json($other->get('/api/workspace/goals'))['goals']), $this->json($other->get('/api/workspace/focus/current'))['session']]);
        }
        $this->assertSame('secret task', $this->db->value('SELECT title FROM tasks WHERE id = ?', [$t['id']]));
        $this->assertSame('active', $this->db->value('SELECT status FROM focus_sessions WHERE id = ?', [$f['id']]));
    }

    public function testWorkspaceRoutesRequireSignIn(): void
    {
        $anon = $this->client(); $id = self::UNKNOWN;
        foreach ([['GET', '/api/workspace/tasks'], ['POST', '/api/workspace/tasks'], ['POST', '/api/workspace/tasks/from-source'], ['PATCH', "/api/workspace/tasks/$id"], ['DELETE', "/api/workspace/tasks/$id"], ['GET', '/api/workspace/notes'], ['POST', '/api/workspace/notes'], ['GET', "/api/workspace/notes/$id"],
                 ['PATCH', "/api/workspace/notes/$id"], ['DELETE', "/api/workspace/notes/$id"], ['GET', '/api/workspace/goals'], ['POST', '/api/workspace/goals'], ['PATCH', "/api/workspace/goals/$id"], ['DELETE', "/api/workspace/goals/$id"], ['GET', '/api/workspace/focus'],
                 ['GET', '/api/workspace/focus/current'], ['POST', '/api/workspace/focus'], ['POST', "/api/workspace/focus/$id/pause"], ['POST', "/api/workspace/focus/$id/resume"], ['POST', "/api/workspace/focus/$id/finish"], ['POST', "/api/workspace/focus/$id/cancel"], ['GET', '/api/workspace/progress']] as [$m, $p]) {
            $this->assertSame(401, $anon->call($m, $p, $m === 'GET' || $m === 'DELETE' ? null : [])->status, "$m $p");
        }
    }

    public function testExamAssignmentResourceAndQuizBecomePersonalTasks(): void
    {
        $adm = $this->admin(); $s = $this->student('s@example.test');
        $a = $this->content($adm, 'assignments', ['title' => 'Essay', 'dueAt' => '2099-02-01T12:00:00Z']);
        $e = $this->content($adm, 'exams', ['title' => 'Midterm', 'examAt' => '2099-03-01T08:00:00Z']);
        $r = $this->content($adm, 'resources', ['title' => 'Slides']); $q = $this->publishQuiz($adm);
        $draft = $this->content($adm, 'assignments', ['title' => 'Hidden', 'status' => 'draft']);
        $made = [];
        foreach ([['assignment', $a['id'], 'Do: Essay', '2099-02-01T12:00:00.000Z'], ['exam', $e['id'], 'Prepare for: Midterm', '2099-03-01T08:00:00.000Z'], ['resource', $r['id'], 'Study: Slides', null], ['quiz', $q, 'Practice: Networking basics', null]] as [$type, $id, $title, $due]) {
            $res = $this->json($s->post('/api/workspace/tasks/from-source', ['sourceType' => $type, 'sourceId' => $id]), 201);
            $this->assertSame([true, $title, $due, $type, $id], [$res['created'], $res['task']['title'], $res['task']['dueAt'], $res['task']['sourceType'], $res['task']['sourceId']]);
            $made[$type] = $res['task']['id'];
        }
        $again = $this->json($s->post('/api/workspace/tasks/from-source', ['sourceType' => 'exam', 'sourceId' => $e['id']]), 200);
        $this->assertSame([false, $made['exam']], [$again['created'], $again['task']['id']], 'no duplicate open task for the same source');
        $s->patch("/api/workspace/tasks/{$made['exam']}", ['status' => 'completed']);
        $this->assertSame(true, $this->json($s->post('/api/workspace/tasks/from-source', ['sourceType' => 'exam', 'sourceId' => $e['id']]), 201)['created'], 'a finished task may be started again');
        $this->assertSame(400, $s->post('/api/workspace/tasks/from-source', ['sourceType' => 'assignment', 'sourceId' => $draft['id']])->status, 'invisible content cannot be linked');
        $this->assertSame(400, $s->post('/api/workspace/tasks/from-source', ['sourceType' => 'task', 'sourceId' => $made['quiz']])->status);
        $this->assertSame(['assignment'], array_column($this->json($s->get('/api/workspace/tasks?sourceType=assignment'))['tasks'], 'sourceType'));
        $out = $this->student('o@example.test'); $g = $this->db->value('SELECT id FROM user_groups LIMIT 1');
        $grp = $this->content($adm, 'exams', ['title' => 'Other class', 'examAt' => '2099-04-01T08:00:00Z', 'groupId' => (function () { $id = Ids::uuidv7(); $this->db->exec('INSERT INTO user_groups (id, name, created_at, updated_at) VALUES (?,?,?,?)', [$id, 'Class Z', Clock::db(), Clock::db()]); return $id; })()]);
        $this->assertSame(400, $s->post('/api/workspace/tasks', ['title' => 'x', 'sourceType' => 'exam', 'sourceId' => $grp['id']])->status, 'group scoping applies to links too');
    }

    public function testNotesLinkToLearningContentAndAreSearchable(): void
    {
        $adm = $this->admin(); $s = $this->student('n@example.test'); $other = $this->student('n2@example.test');
        $r = $this->content($adm, 'resources', ['title' => 'Slides']); $draft = $this->content($adm, 'resources', ['title' => 'Draft', 'status' => 'draft']);
        $t = $this->task($s, ['title' => 'mine']); $foreign = $this->task($other, ['title' => 'theirs']);
        $n = $this->json($s->post('/api/workspace/notes', ['title' => 'Slides notes', 'content' => 'TCP is 100% reliable? no', 'links' => [['type' => 'resource', 'id' => $r['id']], ['type' => 'task', 'id' => $t['id']], ['type' => 'resource', 'id' => $r['id']]]]), 201)['note'];
        $this->assertSame([['type' => 'resource', 'id' => $r['id']], ['type' => 'task', 'id' => $t['id']]], $n['links'], 'links deduplicate');
        $this->json($s->post('/api/workspace/notes', ['title' => 'Plain', 'content' => 'nothing linked']), 201);
        $ids = fn(string $qs) => array_column($this->json($s->get('/api/workspace/notes' . $qs))['notes'], 'title');
        $this->assertSame(['Slides notes'], $ids("?linkType=resource&linkId={$r['id']}"), 'resource -> its notes');
        $this->assertSame(['Slides notes'], $ids('?q=' . rawurlencode('100%')), 'a literal % in the search');
        $this->assertSame([], $ids('?q=' . rawurlencode('1_0')), 'a literal _ in the search');
        $this->assertSame(2, count($ids('')));
        $this->assertSame(400, $s->get("/api/workspace/notes?linkType=resource")->status, 'linkType needs linkId');
        $list = $this->json($s->get('/api/workspace/notes'))['notes'][0];
        $this->assertTrue(isset($list['excerpt']) && !isset($list['content']), 'lists carry an excerpt, not the full content');
        foreach ([[['type' => 'resource', 'id' => $draft['id']]], [['type' => 'task', 'id' => $foreign['id']]], [['type' => 'goal', 'id' => self::UNKNOWN]], [['type' => 'resource']], 'x', array_fill(0, 21, ['type' => 'resource', 'id' => $r['id']])] as $bad) {
            $this->assertSame(400, $s->post('/api/workspace/notes', ['title' => 'T', 'links' => $bad])->status, json_encode($bad));
        }
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM note_links WHERE entity_id = ?", [$foreign['id']]));
        $u = $this->json($s->patch("/api/workspace/notes/{$n['id']}", ['links' => [], 'archived' => true]))['note'];
        $this->assertSame([[], true], [$u['links'], $u['archived']]);
        $this->assertSame(['Slides notes'], $ids('?archived=true'));
        $this->assertSame(['Plain'], $ids(''), 'archived notes leave the default list');
        $this->assertSame(200, $s->patch("/api/workspace/notes/{$n['id']}", ['archived' => false, 'content' => ''])->status);
        $this->assertSame(400, $s->post('/api/workspace/notes', ['title' => 'T', 'content' => str_repeat('x', 20001)])->status);
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'note_created' AND entity_id = ?", [$n['id']]));
        $this->assertSame(204, $s->delete("/api/workspace/notes/{$n['id']}")->status);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM note_links WHERE note_id = ?', [$n['id']]), 'links go with the note');
    }

    public function testGoalsAreSelfReportedAndNeverPayXp(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $s = $this->student('g@example.test');
        $g = $this->json($s->post('/api/workspace/goals', ['title' => '10 quizzes', 'targetValue' => 10, 'unit' => 'quizzes', 'endAt' => '2026-05-10T00:00:00Z']), 201)['goal'];
        $this->assertSame([10.0, 0.0, 0.0, 'active'], [$g['targetValue'], $g['currentValue'], $g['progressPercent'], $g['status']]);
        $p = $this->json($s->patch("/api/workspace/goals/{$g['id']}", ['currentValue' => 4]))['goal'];
        $this->assertSame([40.0, 'active'], [$p['progressPercent'], $p['status']]);
        $d = $this->json($s->patch("/api/workspace/goals/{$g['id']}", ['currentValue' => 12]))['goal'];
        $this->assertSame([10.0, 100.0, 'completed'], [$d['currentValue'], $d['progressPercent'], $d['status']], 'capped at the target and completed automatically');
        $this->assertSame('active', $this->json($s->patch("/api/workspace/goals/{$g['id']}", ['currentValue' => 3]))['goal']['status'], 'lowering progress reopens it');
        $this->assertSame(0, $this->xpOf('g@example.test') + $this->count("SELECT COUNT(*) FROM user_badges"), 'goals never pay XP or badges');
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'goal_created'"));
        $this->freezeAt('2026-05-11 00:00:00');
        $this->assertSame('expired', $this->json($s->get('/api/workspace/goals'))['goals'][0]['status'], 'a goal past its end expires');
        foreach ([['title' => 'x'], ['title' => 'x', 'targetValue' => 0], ['title' => 'x', 'targetValue' => '5'], ['title' => 'x', 'targetValue' => -1], ['title' => 'x', 'targetValue' => 5, 'currentValue' => 'a'], ['title' => 'x', 'targetValue' => 5, 'startAt' => '2026-05-02T00:00:00Z', 'endAt' => '2026-05-01T00:00:00Z'], ['title' => 'x', 'targetValue' => 5, 'endAt' => 'someday'], ['title' => 'x', 'targetValue' => 5, 'status' => 'completed']] as $bad) {
            $this->assertSame(400, $s->post('/api/workspace/goals', $bad)->status, json_encode($bad));
        }
        $this->assertSame(204, $s->delete("/api/workspace/goals/{$g['id']}")->status);
    }

    public function testFocusTimeIsMeasuredByTheServerThroughPauseAndResume(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $s = $this->student('f@example.test');
        $f = $this->json($s->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session'];
        $this->assertSame(['active', 1500, 0, 1500], [$f['status'], $f['plannedSeconds'], $f['focusSeconds'], $f['remainingSeconds']]);
        $this->assertSame('FOCUS_ALREADY_RUNNING', $this->json($s->post('/api/workspace/focus', ['timerType' => 'focus_50']), 409)['error']['code']);
        $this->freezeAt('2026-05-01 10:10:00');
        $p = $this->json($s->post("/api/workspace/focus/{$f['id']}/pause"))['session'];
        $this->assertSame(['paused', 600], [$p['status'], $p['focusSeconds']]);
        $this->assertSame(409, $s->post("/api/workspace/focus/{$f['id']}/pause")->status);
        $this->freezeAt('2026-05-01 10:40:00');   // 30 minutes of NOT focusing
        $this->assertSame(600, $this->json($s->get('/api/workspace/focus/current'))['session']['focusSeconds'], 'paused time never counts');
        $r = $this->json($s->post("/api/workspace/focus/{$f['id']}/resume"))['session'];
        $this->assertSame(409, $s->post("/api/workspace/focus/{$f['id']}/resume")->status);
        $this->freezeAt('2026-05-01 10:54:00');   // 14 minutes more: 600 + 840 = 1440 s = 96% of 25 min
        $this->assertSame(1440, $this->json($s->get('/api/workspace/focus/current'))['session']['focusSeconds']);
        $done = $this->json($s->post("/api/workspace/focus/{$f['id']}/finish"))['session'];
        $this->assertSame(['completed', 1440, null], [$done['status'], $done['focusSeconds'], $done['remainingSeconds']]);
        $this->assertSame(200, $s->post("/api/workspace/focus/{$f['id']}/finish")->status, 'a retried finish is harmless');
        $this->assertSame(409, $s->post("/api/workspace/focus/{$f['id']}/cancel")->status);
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'focus_completed'"), 'one completion event');
        $this->assertSame(4, $this->xpOf('f@example.test'), '1440 s = 4 blocks of 5 minutes = 4 XP');
        $this->assertSame([null], [$this->json($s->get('/api/workspace/focus/current'))['session']]);
        $h = $this->json($s->get('/api/workspace/focus'));
        $this->assertSame([1, 'completed'], [$h['total'], $h['sessions'][0]['status']]);
    }

    public function testEndingEarlyIsInterruptedAndNeverRewardedAndCancelIsRecorded(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $s = $this->student('e@example.test');
        $f = $this->json($s->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session'];
        $this->freezeAt('2026-05-01 10:10:00');
        $r = $this->json($s->post("/api/workspace/focus/{$f['id']}/finish"))['session'];
        $this->assertSame(['interrupted', 600], [$r['status'], $r['focusSeconds']], '600 of 1500 s is below 90%');
        $c = $this->json($s->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session'];
        $this->assertSame('cancelled', $this->json($s->post("/api/workspace/focus/{$c['id']}/cancel"))['session']['status']);
        $this->assertSame([0, 0], [$this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'focus_completed'"), $this->xpOf('e@example.test')]);
        $this->assertSame(['cancelled', 'interrupted'], array_column($this->json($s->get('/api/workspace/focus'))['sessions'], 'status') === ['cancelled', 'interrupted'] ? ['cancelled', 'interrupted'] : []);
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM focus_sessions WHERE ended_at IS NOT NULL"), 'ended sessions carry an end time (DB rule)');
    }

    public function testASessionThatRunsOutCompletesItselfAndBreaksNeverPay(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $s = $this->student('a@example.test');
        $f = $this->json($s->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session'];
        $this->freezeAt('2026-05-01 12:00:00');   // the student walked away for two hours
        $this->assertNull($this->json($s->get('/api/workspace/focus/current'))['session'], 'it already ended');
        $row = $this->db->one('SELECT status, focus_seconds, ended_at FROM focus_sessions WHERE id = ?', [$f['id']]);
        $this->assertSame(['completed', 1500, '2026-05-01 10:25:00.000'], [$row['status'], (int) $row['focus_seconds'], $row['ended_at']], 'focus is capped at the plan; the end is when it ran out, not when it was noticed');
        $this->assertSame(5, $this->xpOf('a@example.test'));
        $b = $this->json($s->post('/api/workspace/focus', ['timerType' => 'short_break']), 201)['session'];
        $this->freezeAt('2026-05-01 12:06:00');
        $this->app['focus']->sweep();
        $this->assertSame('completed', $this->db->value('SELECT status FROM focus_sessions WHERE id = ?', [$b['id']]), 'cron settles sessions nobody looked at');
        $this->assertSame(5, $this->xpOf('a@example.test'), 'breaks are not focus');
        $p = $this->json($s->post('/api/workspace/focus', ['timerType' => 'focus_50']), 201)['session'];
        $s->post("/api/workspace/focus/{$p['id']}/pause");
        $this->freezeAt('2026-05-02 01:00:00');
        $this->assertNull($this->json($s->get('/api/workspace/focus/current'))['session']);
        $this->assertSame('interrupted', $this->db->value('SELECT status FROM focus_sessions WHERE id = ?', [$p['id']]), 'paused for over 12 hours');
        $this->assertSame(201, $s->post('/api/workspace/focus', ['timerType' => 'focus_25'])->status, 'a finished-but-unseen session never blocks a new one');
    }

    public function testFocusInputsAndAssociations(): void
    {
        $adm = $this->admin(); $s = $this->student('x@example.test'); $o = $this->student('y@example.test');
        $mine = $this->task($s, ['title' => 'mine']); $theirs = $this->task($o, ['title' => 'theirs']);
        $draftQuiz = $this->json($adm->post('/api/admin/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $quiz = $this->publishQuiz($adm); $res = $this->content($adm, 'resources', ['title' => 'R']); $asg = $this->content($adm, 'assignments', ['title' => 'A']);
        foreach ([['timerType' => 'custom'], ['timerType' => 'custom', 'plannedMinutes' => 0], ['timerType' => 'custom', 'plannedMinutes' => 181], ['timerType' => 'focus_25', 'plannedMinutes' => 10], ['timerType' => 'nap'], ['timerType' => 'focus_25', 'taskId' => $theirs['id']],
                 ['timerType' => 'focus_25', 'quizId' => $draftQuiz], ['timerType' => 'focus_25', 'taskId' => 'nope'], ['timerType' => 'focus_25', 'status' => 'completed'], ['timerType' => 'focus_25', 'focusSeconds' => 9999]] as $bad) {
            $this->assertSame(400, $s->post('/api/workspace/focus', $bad)->status, json_encode($bad));
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM focus_sessions'));
        $f = $this->json($s->post('/api/workspace/focus', ['timerType' => 'custom', 'plannedMinutes' => 40, 'taskId' => $mine['id'], 'quizId' => $quiz, 'resourceId' => $res['id'], 'assignmentId' => $asg['id']]), 201)['session'];
        $this->assertSame([2400, $mine['id'], $quiz, $res['id'], $asg['id']], [$f['plannedSeconds'], $f['taskId'], $f['quizId'], $f['resourceId'], $f['assignmentId']]);
        $s->post("/api/workspace/focus/{$f['id']}/cancel");
        $g = $this->json($s->post('/api/workspace/goals', ['title' => 'G', 'targetValue' => 3]), 201)['goal'];
        $this->assertSame($g['id'], $this->json($s->post('/api/workspace/focus', ['timerType' => 'long_break', 'goalId' => $g['id']]), 201)['session']['goalId']);
        $this->assertSame(204, $s->delete("/api/workspace/tasks/{$mine['id']}")->status, 'deleting a task keeps its focus history');
        $this->assertNull($this->db->value('SELECT task_id FROM focus_sessions WHERE id = ?', [$f['id']]));
    }

    public function testProgressSummarisesOnlyThisStudentsWindow(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $s = $this->student('p@example.test'); $o = $this->student('q@example.test');
        $quiz = $this->publishQuiz($adm);
        $this->takeQuiz($s, $quiz, false); $this->freezeAt('2026-05-03 10:00:00'); $this->takeQuiz($s, $quiz, true); $this->takeQuiz($o, $quiz, true);
        $a = $this->task($s, ['title' => 'A', 'dueAt' => '2026-05-03T09:00:00Z']); $this->task($s, ['title' => 'B', 'dueAt' => '2026-05-03T09:30:00Z']); $this->task($s, ['title' => 'C']);
        $s->patch("/api/workspace/tasks/{$a['id']}", ['status' => 'completed']);
        $f = $this->json($s->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201)['session'];
        $this->freezeAt('2026-05-03 10:25:00'); $s->post("/api/workspace/focus/{$f['id']}/finish");
        $this->freezeAt('2026-05-04 10:00:00');
        $p = $this->json($s->get('/api/workspace/progress?days=7'))['progress'];
        $this->assertSame([2, 1, 0.0 + 50.0, 100.0], [$p['quizzes']['attempts'], $p['quizzes']['distinctQuizzes'], $p['quizzes']['averagePercentage'], $p['quizzes']['bestPercentage']]);
        $this->assertSame([2, 1, 3, 1, 2], [$p['tasks']['plannedInWindow'], $p['tasks']['plannedCompleted'], $p['tasks']['createdInWindow'], $p['tasks']['completedInWindow'], $p['tasks']['open']]);
        $this->assertSame([1, 25, 1], [$p['focus']['sessionsCompleted'], $p['focus']['minutes'], $p['tasks']['overdue']], 'only B is open and past due; C has no due date');
        $this->assertSame(['xp', 'level', 'streak', 'badgesEarned'], array_values(array_intersect(array_keys($p['gamification']), ['xp', 'level', 'streak', 'badgesEarned'])));
        $this->assertTrue(count($p['recentActivity']) >= 3 && $p['recentActivity'][0]['at'] >= $p['recentActivity'][1]['at'], 'newest first');
        $narrow = $this->json($s->get('/api/workspace/progress?days=1'))['progress'];
        $this->assertSame(0, $narrow['quizzes']['attempts'], 'a shorter window sees less');
        $this->assertSame(400, $s->get('/api/workspace/progress?days=0')->status);
        $this->assertSame(400, $s->get('/api/workspace/progress?days=91')->status);
        $other = $this->json($o->get('/api/workspace/progress'))['progress'];
        $this->assertSame([1, 0, 0], [$other['quizzes']['attempts'], $other['tasks']['createdInWindow'], $other['focus']['minutes']], 'nothing of the first student leaks');
    }
}
