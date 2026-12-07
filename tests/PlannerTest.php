<?php
declare(strict_types=1);

use AryaHub\Core\Clock;
use AryaHub\Modules\Workspace\PlannerService;

/** Planner: planning fields on tasks, ranges, repeats, the proposal, templates, ownership and the migration gate. */
final class PlannerTest extends ApiTestCase
{
    private function at(string $t): void { Clock::freeze(new DateTimeImmutable($t, new DateTimeZone('UTC'))); }
    private function create(Client $c, array $body): array { return $this->json($c->post('/api/workspace/tasks', $body), 201)['task']; }
    private function range(Client $c, string $from, string $to): array { return $this->json($c->get("/api/workspace/planner?from=$from&to=$to")); }

    public function testPlanningFieldsAreStoredValidatedAndFiltered(): void
    {
        $s = $this->student();
        $task = $this->create($s, ['title' => 'Chapter 2', 'plan' => ['plannedDate' => '2026-05-03', 'estimateMinutes' => 40, 'blockStart' => '16:00', 'blockEnd' => '16:40', 'important' => true, 'checklist' => [['text' => 'Read'], ['text' => 'Solve', 'done' => true]]]]);
        $this->assertSame(['2026-05-03', 40, '16:00', '16:40', true, null], [$task['plan']['plannedDate'], $task['plan']['estimateMinutes'], $task['plan']['blockStart'], $task['plan']['blockEnd'], $task['plan']['important'], $task['plan']['repeat']]);
        $this->assertSame([['text' => 'Read', 'done' => false], ['text' => 'Solve', 'done' => true]], $task['plan']['checklist']);
        $patched = $this->json($s->patch("/api/workspace/tasks/{$task['id']}", ['plan' => ['plannedDate' => '2026-05-04']]))['task'];
        $this->assertSame(['2026-05-04', 40], [$patched['plan']['plannedDate'], $patched['plan']['estimateMinutes']], 'a partial plan keeps the rest');
        foreach ([['plannedDate' => '2026-02-30'], ['estimateMinutes' => 0], ['blockStart' => '10:00', 'blockEnd' => '09:00'], ['repeat' => 'hourly'], ['subjectId' => '01890000-0000-7000-8000-000000000000'], ['checklist' => [['text' => '']]], ['owner' => 'x']] as $bad) {
            $this->assertSame(400, $s->post('/api/workspace/tasks', ['title' => 'x', 'plan' => $bad])->status, json_encode($bad));
        }
        $this->create($s, ['title' => '100% other']);
        $this->assertSame(1, $this->json($s->get('/api/workspace/tasks?important=true'))['total']);
        $this->assertSame(1, $this->json($s->get('/api/workspace/tasks?q=' . rawurlencode('0%')))['total'], 'the search text is not a pattern');
    }

    public function testRangeShowsThePeriodAndWhatIsStillOpenToTheOwnerOnly(): void
    {
        $this->at('2026-05-03 08:00:00');
        $s = $this->student(); $other = $this->student();
        $a = $this->create($s, ['title' => 'In range', 'plan' => ['plannedDate' => '2026-05-04', 'estimateMinutes' => 30]]);
        $this->create($s, ['title' => 'Left behind', 'plan' => ['plannedDate' => '2026-05-01']]);
        $this->create($s, ['title' => 'Later', 'plan' => ['plannedDate' => '2026-06-20']]);
        $this->create($s, ['title' => 'Due late evening', 'dueAt' => '2026-05-04T21:00:00Z']);
        $r = $this->range($s, '2026-05-02', '2026-05-08');
        $days = array_column($r['tasks'], 'day', 'title');
        ksort($days);
        $this->assertSame(['Due late evening' => '2026-05-05', 'In range' => '2026-05-04', 'Left behind' => null], $days, 'Tehran days');
        $this->assertSame(120, $r['dailyMinutes']);
        $this->assertSame([], $this->range($other, '2026-05-02', '2026-05-08')['tasks']);
        $this->assertSame(404, $other->patch("/api/workspace/tasks/{$a['id']}", ['plan' => ['important' => true]])->status);
        $this->assertSame(400, $s->get('/api/workspace/planner?from=2026-01-01&to=2026-05-08')->status);
        $this->assertSame(401, $this->client()->get('/api/workspace/planner?from=2026-05-02&to=2026-05-08')->status);
        $this->assertSame(400, $s->put('/api/workspace/planner/settings', ['dailyMinutes' => 5])->status);
        $this->json($s->put('/api/workspace/planner/settings', ['dailyMinutes' => 60]));
        $this->assertSame(60, $this->range($s, '2026-05-02', '2026-05-08')['dailyMinutes']);
        $this->assertSame(['overdue' => 0, 'today' => 0], $this->json($s->get('/api/workspace/planner/reminders')));
        $this->at('2026-05-04 22:00:00');
        $this->assertSame(['overdue' => 1, 'today' => 0], $this->json($s->get('/api/workspace/planner/reminders')));
    }

    public function testRepeatRules(): void
    {
        $this->at('2026-05-03 08:00:00');   // a Sunday
        $this->assertSame('2026-05-04', PlannerService::nextDay('daily', '2026-05-03'));
        $this->assertSame('2026-05-04', PlannerService::nextDay('daily', '2026-04-20'), 'never in the past');
        $this->assertSame('2026-05-08', PlannerService::nextDay('weekly', '2026-04-24'));
        $this->assertSame('2026-05-06', PlannerService::nextDay('days:0,3', '2026-05-03'));
        $this->assertSame('2026-05-10', PlannerService::nextDay('days:0', '2026-05-03'));
        $s = $this->student();
        $task = $this->create($s, ['title' => 'Words', 'dueAt' => '2026-05-03T14:00:00Z', 'plan' => ['plannedDate' => '2026-05-03', 'repeat' => 'daily', 'checklist' => [['text' => 'ten', 'done' => true]]]]);
        foreach (['completed', 'pending', 'completed'] as $status) { $this->json($s->patch("/api/workspace/tasks/{$task['id']}", ['status' => $status])); }
        $open = $this->json($s->get('/api/workspace/tasks?status=open'))['tasks'];
        $this->assertSame(1, count($open), 'one next occurrence, even after undo and redo');
        $this->assertSame(['2026-05-04', 'daily', false, '2026-05-04T14:00:00Z'], [$open[0]['plan']['plannedDate'], $open[0]['plan']['repeat'], $open[0]['plan']['checklist'][0]['done'], substr($open[0]['dueAt'], 0, 19) . 'Z']);
    }

    public function testTheProposalSavesNothingAndRespectsTheDailyTime(): void
    {
        $this->at('2026-05-03 08:00:00');
        $adm = $this->admin(); $s = $this->student();
        $this->json($adm->post('/api/admin/exams', ['title' => 'Midterm', 'examAt' => '2026-05-07T08:00:00Z', 'status' => 'published', 'visibility' => 'platform']), 201);
        $items = $this->json($s->get('/api/workspace/planner/draft'))['items'];
        $this->assertSame(['2026-05-04', '2026-05-05', '2026-05-06'], array_column($items, 'plannedDate'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM tasks'));
        $this->json($s->put('/api/workspace/planner/settings', ['dailyMinutes' => 30]));
        $this->create($s, ['title' => 'Busy', 'plan' => ['plannedDate' => '2026-05-06', 'estimateMinutes' => 30]]);
        $this->assertSame(['2026-05-03', '2026-05-04', '2026-05-05'], array_column($this->json($s->get('/api/workspace/planner/draft'))['items'], 'plannedDate'));
        $this->create($s, ['title' => 'Study', 'sourceType' => 'exam', 'sourceId' => $items[0]['sourceId']]);
        $this->assertSame([], $this->json($s->get('/api/workspace/planner/draft'))['items']);
    }

    public function testTemplatesBelongToTheirOwner(): void
    {
        $s = $this->student(); $other = $this->student();
        $this->assertSame(400, $s->post('/api/workspace/planner/templates', ['name' => 'x', 'items' => [['title' => 'a', 'dayOffset' => 20]]])->status);
        $t = $this->json($s->post('/api/workspace/planner/templates', ['name' => 'Week', 'items' => [['title' => 'a', 'dayOffset' => 0, 'minutes' => 20]]]), 201)['template'];
        $this->assertSame(1, count($this->json($s->get('/api/workspace/planner/templates'))['templates']));
        $this->assertSame([], $this->json($other->get('/api/workspace/planner/templates'))['templates']);
        $this->assertSame(404, $other->delete("/api/workspace/planner/templates/{$t['id']}")->status);
        $this->assertSame(204, $s->delete("/api/workspace/planner/templates/{$t['id']}")->status);
    }

    public function testBeforeTheMigrationTasksWorkAsBefore(): void
    {
        $s = $this->student();
        $this->db->exec("DELETE FROM schema_migrations WHERE name = '015_planner.sql'");
        try {
            $task = $this->create($s, ['title' => 'Plain']);
            $this->assertFalse(isset($task['plan']));
            $this->json($s->patch("/api/workspace/tasks/{$task['id']}", ['status' => 'completed']));
            $this->assertSame(409, $s->get('/api/workspace/planner?from=2026-05-02&to=2026-05-08')->status);
            $this->assertSame(409, $s->post('/api/workspace/tasks', ['title' => 'x', 'plan' => ['important' => true]])->status);
            $this->json($s->get('/api/workspace/planner/reminders'));
        } finally {
            $this->db->exec("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('015_planner.sql', ?, UTC_TIMESTAMP(3))", [hash_file('sha256', dirname(__DIR__) . '/database/migrations/015_planner.sql')]);
        }
    }
}
