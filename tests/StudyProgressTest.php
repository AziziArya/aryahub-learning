<?php
declare(strict_types=1);

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Modules\Study\StudyStats;

/** Missions, level rewards, the shielded streak, statistics and "studying together". */
final class StudyProgressTest extends ApiTestCase
{
    private function at(string $utc): void { Clock::freeze(new DateTimeImmutable($utc, new DateTimeZone('UTC'))); }

    private function round(Client $s, string $from, string $to, array $extra = []): void
    {
        $this->at($from);
        $this->json($s->post('/api/study/sessions', ['rhythm' => 'pomodoro'] + $extra), 201);
        $this->at($to);
        $this->json($s->get('/api/study'));
    }

    private function missionXp(): int { return (int) $this->db->value("SELECT COALESCE(SUM(amount), 0) FROM xp_events WHERE source_type = 'study_mission'"); }

    public function testShieldCoversOneMissedDayAWeek(): void
    {
        $h = 1500;
        // 2026-11-28 is a Saturday
        $days = ['2026-11-28' => $h, '2026-11-29' => $h, '2026-12-01' => $h];
        $r = StudyStats::streak($days, '2026-12-02');
        $this->assertSame([3, false, false, ['2026-11-30']], [$r['days'], $r['todayDone'], $r['shieldLeft'], $r['shielded']]);
        $this->assertSame(0, StudyStats::streak($days, '2026-12-04')['days'], 'a second missed day in the week ends it');
        $this->assertSame(3, StudyStats::streak($days, '2026-12-04')['best']);
        $this->assertSame([1, true], [StudyStats::streak(['2026-12-02' => $h], '2026-12-02')['days'], StudyStats::streak(['2026-12-02' => $h], '2026-12-02')['shieldLeft']]);
        $this->assertSame(0, StudyStats::streak(['2026-12-02' => $h - 1], '2026-12-02')['days'], 'under 25 minutes');
        // Friday and Saturday are in different weeks, each with its own shield
        $this->assertSame(1, StudyStats::streak(['2026-12-02' => $h], '2026-12-04')['days']);
        $this->assertSame(1, StudyStats::streak(['2026-12-03' => $h], '2026-12-06')['days']);
        $this->assertSame('2026-11-28', StudyStats::weekStart('2026-12-04'));
        $this->assertSame('2026-12-05', StudyStats::weekStart('2026-12-05'));
    }

    public function testWeekYearAndBestHourUseTehranTime(): void
    {
        $rows = [['started_at' => '2026-12-04 21:00:00', 'focus_seconds' => 600],   // Saturday 00:30 in Tehran
            ['started_at' => '2026-12-05 15:00:00', 'focus_seconds' => 1500], ['started_at' => '2026-12-01 15:10:00', 'focus_seconds' => 1500]];
        $days = StudyStats::days($rows);
        $week = StudyStats::week($days, '2026-12-06');
        $this->assertSame(['2026-12-05', 35, 25, 35], [$week['start'], $week['minutes'], $week['previousMinutes'], $week['days'][0]['minutes']]);
        $this->assertSame(['2026-12-01' => 25, '2026-12-05' => 35], StudyStats::year($days, '2026-12-06')['minutes']);
        $this->assertSame(18, StudyStats::bestHour($rows, '2026-12-06'));
        $this->assertSame(null, StudyStats::bestHour(array_slice($rows, 0, 2), '2026-12-06'), 'too few to compare');
    }

    public function testMissionsPayOncePerDayAndStopAtThree(): void
    {
        $s = $this->student();
        $this->at('2026-12-01 06:00:00');
        $p = $this->json($s->get('/api/study/progress'));
        $this->assertSame([['minutes', 'rounds', 'intention'], 0], [array_column($p['missions'], 'id'), $this->missionXp()]);
        $this->round($s, '2026-12-01 06:00:00', '2026-12-01 06:30:00', ['intention' => 'مرور']);
        $p = $this->json($s->get('/api/study/progress'));
        $this->assertSame([true, false, true], array_column($p['missions'], 'done'));
        $this->assertSame(20, $this->missionXp());
        $this->round($s, '2026-12-01 07:00:00', '2026-12-01 07:30:00');
        $this->round($s, '2026-12-01 08:00:00', '2026-12-01 08:30:00');
        $this->json($s->get('/api/study/progress'));
        $p = $this->json($s->get('/api/study/progress'));
        $this->assertSame(30, $this->missionXp(), 'asking again or studying more pays nothing more');
        $this->assertSame([1, true, 75], [$p['streak']['days'], $p['streak']['todayDone'], $p['week']['minutes']]);
        $this->assertSame($p['level']['xp'], (int) $this->db->value('SELECT SUM(amount) FROM xp_events'), 'one ledger with the rest of the site');
        // 21:00 UTC is already the next day in Tehran
        $this->round($s, '2026-12-01 21:00:00', '2026-12-01 21:30:00');
        $this->json($s->get('/api/study/progress'));
        $this->assertSame(40, $this->missionXp());
    }

    public function testShortRoundsDoNotFinishTheRoundMission(): void
    {
        $s = $this->student();
        foreach (['06', '07'] as $h) {
            $this->at("2026-12-01 $h:00:00");
            $this->json($s->post('/api/study/sessions', ['rhythm' => 'custom', 'minutes' => 5, 'breakMinutes' => 1]), 201);
            $this->at("2026-12-01 $h:10:00");
            $this->json($s->get('/api/study'));
        }
        $this->assertSame([false, false, false], array_column($this->json($s->get('/api/study/progress'))['missions'], 'done'));
    }

    public function testLooksOpenWithTheLevelOnTheServer(): void
    {
        $s = $this->student();
        $this->assertSame(1, $this->json($s->get('/api/study'))['level']);
        foreach ([['scene' => 'city'], ['face' => 'analog'], ['plant' => 'pomegranate']] as $locked) {
            $r = $s->put('/api/study/settings', $locked);
            $this->assertSame(409, $r->status, json_encode($locked));
        }
        $this->json($s->put('/api/study/settings', ['scene' => 'rain', 'face' => 'flip', 'plant' => 'tulip']));
        $uid = $this->db->value("SELECT id FROM users WHERE role = 'student'");
        $this->db->exec('INSERT INTO xp_events (id, user_id, amount, source_type, reason, idempotency_key, created_at) VALUES (?,?,50,?,?,?,?)', [Ids::uuidv7(), $uid, 'test', 'test', 'test:1', Clock::db()]);
        $this->json($s->put('/api/study/settings', ['scene' => 'cafe', 'face' => 'analog']));
        $this->assertSame(409, $s->put('/api/study/settings', ['scene' => 'city'])->status);
    }

    public function testTheAdministratorHasEveryLookAndAStudentDoesNot(): void
    {
        $admin = $this->admin(); $student = $this->student();
        $this->assertSame([], $this->json($admin->get('/api/study'))['locks']);
        $this->assertTrue($this->json($student->get('/api/study'))['locks'] !== []);
        foreach (\AryaHub\Modules\Study\StudyRewards::LOCKS as $key => $values) {
            foreach (array_keys($values) as $value) {
                $this->assertSame($value, $this->json($admin->put('/api/study/settings', [$key => $value]))['settings'][$key]);
                $this->assertSame(409, $student->put('/api/study/settings', [$key => $value])->status, "$key $value");
            }
        }
        $this->assertSame(1, $this->json($student->get('/api/study'))['level']);
    }

    public function testStudyingTogetherIsOptInAnonymousAndShortLived(): void
    {
        $this->at('2026-12-01 06:00:00');
        $students = [$this->student(), $this->student(), $this->student()];
        $this->assertFalse($this->json($students[0]->get('/api/study'))['settings']['together']);
        $this->assertSame(409, $students[0]->post('/api/study/presence', [])->status, 'off by default');
        $this->json($students[0]->put('/api/study/settings', ['together' => true]));
        $this->assertSame(null, $this->json($students[0]->post('/api/study/presence', []))['count']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM study_presence'), 'nothing without a running session');
        foreach ($students as $i => $s) {
            $this->json($s->put('/api/study/settings', ['together' => true]));
            $this->json($s->post('/api/study/sessions', ['rhythm' => 'pomodoro']), 201);
            $this->assertSame($i === 2 ? 3 : null, $this->json($s->post('/api/study/presence', []))['count']);
        }
        $this->json($students[0]->post('/api/study/presence', []));
        $this->assertSame(3, $this->count('SELECT COUNT(*) FROM study_presence'), 'one row per account');
        $this->assertSame(['token', 'seen_at'], array_column($this->db->all('SHOW COLUMNS FROM study_presence'), 'Field'));
        $ids = array_column($this->db->all('SELECT id FROM users'), 'id');
        foreach (array_column($this->db->all('SELECT token FROM study_presence'), 'token') as $token) { $this->assertFalse(in_array($token, $ids, true)); }
        $this->json($students[2]->put('/api/study/settings', ['together' => false]));
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM study_presence'), 'turning it off removes the row');
        $this->at('2026-12-01 06:15:00');
        $this->json($students[1]->post('/api/study/presence', []));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM study_presence'), 'old rows are deleted');
    }

    public function testOldRowsGoWithoutCron(): void
    {
        $this->at('2026-12-01 06:00:00');
        $s = $this->student(); $other = $this->student();
        $this->json($s->put('/api/study/settings', ['together' => true]));
        $this->json($s->post('/api/study/sessions', ['rhythm' => 'pomodoro']), 201);
        $this->json($s->post('/api/study/presence', []));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM study_presence'));
        $this->at('2026-12-01 06:11:00');
        $this->json($other->get('/api/study'));   // someone who never turned the feature on
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM study_presence'));
    }

    public function testPresenceIsRateLimited(): void
    {
        $this->boot(['rate_limit_enabled' => true]);
        $this->at('2026-12-01 06:00:00');
        $s = $this->student();
        $this->json($s->put('/api/study/settings', ['together' => true]));
        $statuses = [];
        for ($i = 0; $i < 8; $i++) { $statuses[] = $s->post('/api/study/presence', [])->status; }
        $this->assertSame([200, 200, 200, 200, 200, 200, 429, 429], $statuses, 'six heartbeats a minute');
        \Env::truncateData($this->db);
        $this->boot();
    }

    public function testWithoutTheMigrationTogetherStaysOff(): void
    {
        $s = $this->student();
        $this->db->exec('DELETE FROM schema_migrations WHERE name = ?', ['020_study_presence.sql']);
        try {
            $this->assertFalse($this->json($s->get('/api/study'))['togetherAvailable']);
            $this->assertSame(409, $s->post('/api/study/presence', [])->status);
            $this->json($s->put('/api/study/settings', ['together' => false]));
            $this->json($s->get('/api/study/progress'));
        } finally {
            $file = $this->app['config']->root() . '/database/migrations/020_study_presence.sql';
            $this->db->exec('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?,?,?)', ['020_study_presence.sql', hash_file('sha256', $file), Clock::db()]);
        }
    }
}
