<?php
declare(strict_types=1);

use AryaHub\Core\Clock;

/** The study room: settings, the ritual around a server-measured focus session, records. */
final class StudyRoomTest extends ApiTestCase
{
    private function at(string $utc): void { Clock::freeze(new DateTimeImmutable($utc, new DateTimeZone('UTC'))); }

    private function run25(Client $s, array $extra = []): array
    {
        $session = $this->json($s->post('/api/study/sessions', ['rhythm' => 'pomodoro'] + $extra), 201)['session'];
        $this->assertSame(1500, $session['plannedSeconds']);
        return $session;
    }

    public function testSettingsAreCheckedAndKept(): void
    {
        $s = $this->student();
        $d = $this->json($s->get('/api/study'));
        $this->assertSame('digital', $d['settings']['face']);
        $this->assertTrue($d['settings']['chime']);
        $saved = $this->json($s->put('/api/study/settings', ['face' => 'ring', 'seconds' => false, 'focusMinutes' => 45]))['settings'];
        $this->assertSame(['ring', false, 45], [$saved['face'], $saved['seconds'], $saved['focusMinutes']]);
        $this->assertSame('ring', $this->json($s->get('/api/study'))['settings']['face']);
        foreach ([['face' => 'neon'], ['focusMinutes' => 500], ['other' => 1]] as $bad) { $this->assertSame(400, $s->put('/api/study/settings', $bad)->status, json_encode($bad)); }
    }

    public function testRitualSummaryRecordsAndReflection(): void
    {
        $s = $this->student(); $other = $this->student();
        $this->at('2026-12-01 06:00:00');
        $first = $this->run25($s, ['intention' => "  فصل   دوم ", 'mood' => 'calm']);
        $this->assertSame('فصل دوم', $first['study']['intention']);
        $this->assertSame(409, $s->post('/api/study/sessions', ['rhythm' => 'pomodoro'])->status, 'one at a time');
        $this->assertSame(409, $s->get("/api/study/sessions/{$first['id']}/summary")->status);
        $this->assertSame(404, $s->put("/api/study/sessions/{$first['id']}/reflection", ['reflection' => 4])->status, 'not while running');
        $this->at('2026-12-01 06:30:00');
        $this->assertSame(null, $this->json($s->get('/api/study'))['session'], 'it completed by itself');
        $sum = $this->json($s->get("/api/study/sessions/{$first['id']}/summary"))['summary'];
        $this->assertSame([25, 'completed', 1, false], [$sum['minutes'], $sum['status'], $sum['today']['rounds'], $sum['record']['newBestDay']]);
        $this->json($s->put("/api/study/sessions/{$first['id']}/reflection", ['reflection' => 4]));
        $this->assertSame(400, $s->put("/api/study/sessions/{$first['id']}/reflection", ['reflection' => 6])->status);
        $this->assertSame(404, $other->get("/api/study/sessions/{$first['id']}/summary")->status);
        $this->assertSame(404, $other->put("/api/study/sessions/{$first['id']}/reflection", ['reflection' => 1])->status);

        // the next day: two rounds beat the first day
        $this->at('2026-12-02 06:00:00'); $this->run25($s);
        $this->at('2026-12-02 06:30:00'); $this->json($s->get('/api/study'));
        $second = $this->run25($s);
        $this->at('2026-12-02 07:00:00');
        $this->assertSame(2, $this->json($s->get('/api/study'))['today']['rounds']);
        $sum = $this->json($s->get("/api/study/sessions/{$second['id']}/summary"))['summary'];
        $this->assertSame([50, true, 50, false], [$sum['today']['minutes'], $sum['record']['newBestDay'], $sum['record']['bestDayMinutes'], $sum['record']['newLongest']]);
    }

    public function testStoppingEarlyIsRecordedButNeverRewarded(): void
    {
        $s = $this->student();
        $this->at('2026-12-01 06:00:00');
        $session = $this->run25($s);
        $this->at('2026-12-01 06:10:00');
        $this->json($s->post("/api/workspace/focus/{$session['id']}/finish"));
        $sum = $this->json($s->get("/api/study/sessions/{$session['id']}/summary"))['summary'];
        $this->assertSame(['interrupted', 10, 0], [$sum['status'], $sum['minutes'], $sum['today']['rounds']]);
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM xp_events WHERE source_type = 'focus'"));
    }

    public function testLinksAndSubjectAreChecked(): void
    {
        $adm = $this->admin(); $s = $this->student(); $other = $this->student();
        $task = $this->json($other->post('/api/workspace/tasks', ['title' => 'Not mine']), 201)['task']['id'];
        $this->assertSame(400, $s->post('/api/study/sessions', ['rhythm' => 'pomodoro', 'taskId' => $task])->status);
        $this->assertSame(400, $s->post('/api/study/sessions', ['rhythm' => 'pomodoro', 'subjectId' => '00000000-0000-7000-8000-000000000000'])->status);
        $this->assertSame(400, $s->post('/api/study/sessions', ['rhythm' => 'custom', 'minutes' => 400])->status);
        $subject = $this->json($adm->post('/api/admin/subjects', ['name' => 'علوم']), 201)['subject']['id'];
        $session = $this->json($s->post('/api/study/sessions', ['rhythm' => 'custom', 'minutes' => 40, 'breakMinutes' => 8, 'subjectId' => $subject]), 201)['session'];
        $this->assertSame([2400, 8, $subject], [$session['plannedSeconds'], $session['study']['breakMinutes'], $session['study']['subjectId']]);
    }

    public function testBeforeTheMigrationTheRoomStillRunsSessions(): void
    {
        $s = $this->student();
        $this->db->exec("DELETE FROM schema_migrations WHERE name = '018_study_room.sql'");
        try {
            $d = $this->json($s->get('/api/study'));
            $this->assertFalse($d['available']);
            $this->assertSame('digital', $d['settings']['face']);
            $this->assertSame(409, $s->put('/api/study/settings', ['face' => 'ring'])->status);
            $session = $this->run25($s, ['intention' => 'x']);
            $this->assertSame(null, $session['study']);
            $this->json($s->post("/api/workspace/focus/{$session['id']}/cancel"));
            $this->assertSame('cancelled', $this->json($s->get("/api/study/sessions/{$session['id']}/summary"))['summary']['status']);
        } finally {
            $this->db->exec("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('018_study_room.sql', ?, UTC_TIMESTAMP(3))", [hash_file('sha256', dirname(__DIR__) . '/database/migrations/018_study_room.sql')]);
        }
    }
}
