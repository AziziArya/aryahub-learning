<?php
declare(strict_types=1);

/** Permanent deletion by the administrator: what goes, what stays, who may, and what is written to the audit log. */
final class ContentPurgeTest extends ApiTestCase
{
    private function subject(Client $adm, string $name): string { return $this->json($adm->post('/api/admin/subjects', ['name' => $name]), 201)['subject']['id']; }

    private function quiz(Client $adm, string $title): string
    {
        $id = $this->publishQuiz($adm);
        $this->db->exec('UPDATE quizzes SET title = ? WHERE id = ?', [$title, $id]);
        return $id;
    }

    public function testOnlyTheAdministrator(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $id = $this->quiz($adm, 'آزمون');
        foreach (['/api/admin/purge/preview', '/api/admin/purge'] as $url) {
            $this->assertSame(403, $s->post($url, ['entity' => 'quizzes', 'ids' => [$id]])->status);
            $this->assertSame(401, $this->client()->post($url, ['entity' => 'quizzes', 'ids' => [$id]])->status);
        }
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quizzes'));
    }

    public function testAQuizGoesWithItsDependentsAfterTypingTheTitle(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $id = $this->quiz($adm, 'آزمون فصل یک');
        $other = $this->quiz($adm, 'می‌ماند');
        $attempt = $this->json($s->post("/api/quizzes/$id/attempts", []), 201)['attempt']['attemptId'];
        $this->json($s->post("/api/attempts/$attempt/submit", []));
        $this->json($s->post('/api/workspace/tasks/from-source', ['sourceType' => 'quiz', 'sourceId' => $id]), 201);
        $this->json($s->post('/api/study/sessions', ['rhythm' => 'pomodoro']), 201);
        $this->db->exec('UPDATE focus_sessions SET quiz_id = ?', [$id]);
        $xp = (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM xp_events');

        $p = $this->json($adm->post('/api/admin/purge/preview', ['entity' => 'quizzes', 'ids' => [$id]]));
        $this->assertSame('آزمون فصل یک', $p['phrase']);
        $counts = $p['items'][0]['counts'];
        $this->assertSame([1, 1, 1, 1], [$counts['attempts'], $counts['results'], $counts['tasks'], $counts['focusSessions']]);
        $this->assertTrue($counts['events'] > 0);
        $this->assertSame(400, $adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id]])->status);
        $this->assertSame(400, $adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id], 'confirm' => 'می‌ماند'])->status);
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM quizzes'), 'nothing happened yet');

        $this->assertSame(1, $this->json($adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id], 'confirm' => 'آزمون فصل یک']))['deleted']);
        $this->assertSame([$other], array_column($this->db->all('SELECT id FROM quizzes'), 'id'));
        foreach (['quiz_attempts', 'quiz_answers'] as $table) { $this->assertSame(0, $this->count("SELECT COUNT(*) FROM $table"), $table); }
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_versions'));
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM analytics_events WHERE entity_type = 'quiz' AND entity_id = ?", [$id]));
        $this->assertSame('manual', $this->db->value('SELECT source_type FROM tasks'), 'the student keeps the task');
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM focus_sessions WHERE quiz_id IS NULL'), 'study time stays');
        $this->assertSame($xp, (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM xp_events'), 'XP is not taken back');
        $audit = $this->db->one("SELECT actor_user_id, entity_id, metadata, created_at FROM audit_log WHERE action = 'quizzes.deleted'");
        $this->assertSame($id, $audit['entity_id']);
        $this->assertTrue($audit['actor_user_id'] !== null && $audit['created_at'] !== null);
        $this->assertContains('"attempts":1', $audit['metadata']);
    }

    public function testWhereOnlyTheOldTriggersExistItSaysWhatToRun(): void
    {
        $adm = $this->admin();
        $id = $this->quiz($adm, 'قدیمی');
        $migrator = $this->app['migrator'];
        $dir = $this->app['config']->root() . '/database/migrations';
        $run = function (string $file) use ($migrator, $dir): void { foreach ($migrator->statements((string) file_get_contents("$dir/$file")) as $sql) { $this->db->raw($sql); } };
        $run('007_integrity_triggers.optional.sql');
        try {
            $this->assertSame('PURGE_NEEDS_MIGRATION', $this->json($adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id]]), 409)['error']['code']);
            $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quizzes'));
        } finally {
            $run('021_purge_triggers.optional.sql');
        }
        $this->json($adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id]]));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM questions'));
    }

    public function testAfterSetupRunsTheMigrationTheMessageIsGoneAndTheGuardStays(): void
    {
        $adm = $this->admin();
        $migrator = $this->app['migrator'];
        $dir = $this->app['config']->root() . '/database/migrations';
        // a host that only has the strict triggers of 007 and no record of the optional features
        foreach ($migrator->statements((string) file_get_contents("$dir/007_integrity_triggers.optional.sql")) as $sql) { $this->db->raw($sql); }
        $this->db->exec("DELETE FROM schema_features WHERE name IN ('integrity_triggers', 'purge_triggers')");
        $id = $this->quiz($adm, 'پس از setup');
        $this->assertSame('PURGE_NEEDS_MIGRATION', $this->json($adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id]]), 409)['error']['code']);
        $features = $migrator->run()['features'];   // what the Run migrations button does
        $this->assertSame('enabled', $features['purge_triggers']['status']);
        $migrator->run();                            // pressing it again must not bring the strict triggers back
        $this->assertSame('enabled', $migrator->run()['features']['integrity_triggers']['status']);
        $this->assertThrows(\AryaHub\Database\DatabaseException::class, fn() => $this->db->exec('DELETE FROM question_options'));
        $this->json($adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id]]));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quizzes'));
    }

    public function testWhen021IsInPlaceAnotherRefusalIsNotBlamedOnTheMigration(): void
    {
        $adm = $this->admin();
        $id = $this->quiz($adm, 'محافظ دیگر');
        $this->db->raw("CREATE TRIGGER trg_test_refuse BEFORE DELETE ON quiz_ratings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'");
        $this->db->exec("INSERT INTO quiz_ratings (id, quiz_id, user_id, rating, created_at, updated_at) SELECT UUID(), ?, id, 5, NOW(3), NOW(3) FROM users LIMIT 1", [$id]);
        try {
            $this->assertSame('PURGE_BLOCKED', $this->json($adm->post('/api/admin/purge', ['entity' => 'quizzes', 'ids' => [$id], 'confirm' => 'محافظ دیگر']), 409)['error']['code']);
            $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quizzes'));
        } finally {
            $this->db->raw('DROP TRIGGER IF EXISTS trg_test_refuse');
        }
    }

    public function testTheTriggersStillRefuseAnOrdinaryDelete(): void
    {
        $this->quiz($this->admin(), 'منتشرشده');
        $this->assertThrows(\AryaHub\Database\DatabaseException::class, fn() => $this->db->exec('DELETE FROM question_options'));
    }

    public function testBulkDeleteWithoutDependentsNeedsNoTextAndIsAllOrNothing(): void
    {
        $adm = $this->admin();
        $ids = [];
        foreach (['یک', 'دو'] as $t) { $ids[] = $this->json($adm->post('/api/admin/exams', ['title' => $t, 'examAt' => '2027-01-01T08:00:00Z', 'status' => 'published']), 201)['exam']['id']; }
        $this->assertSame(null, $this->json($adm->post('/api/admin/purge/preview', ['entity' => 'exams', 'ids' => $ids]))['phrase']);
        $this->assertSame(404, $adm->post('/api/admin/purge', ['entity' => 'exams', 'ids' => [...$ids, '00000000-0000-7000-8000-000000000000']])->status);
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM exams'));
        $this->assertSame(2, $this->json($adm->post('/api/admin/purge', ['entity' => 'exams', 'ids' => $ids]))['deleted']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM exams'));
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM audit_log WHERE action = 'exams.deleted'"));
    }

    public function testAssignmentAndResourceWithLinksAndAFile(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $a = $this->json($adm->post('/api/admin/assignments', ['title' => 'تکلیف', 'status' => 'published']), 201)['assignment']['id'];
        $r = $this->json($adm->post('/api/admin/resources', ['title' => 'منبع', 'resourceType' => 'link', 'externalUrl' => 'https://example.test/x', 'status' => 'published']), 201)['resource']['id'];
        $this->db->exec('INSERT INTO resource_assignments (resource_id, assignment_id) VALUES (?,?)', [$r, $a]);
        $this->json($s->get("/api/assignments/$a"));
        $p = $this->json($adm->post('/api/admin/purge/preview', ['entity' => 'assignments', 'ids' => [$a]]));
        $this->assertSame(1, $p['items'][0]['counts']['links']);
        $this->json($adm->post('/api/admin/purge', ['entity' => 'assignments', 'ids' => [$a], 'confirm' => 'تکلیف']));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM resource_assignments'));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM resources'));
        $second = $this->json($adm->post('/api/admin/resources', ['title' => 'دومی', 'resourceType' => 'link', 'externalUrl' => 'https://example.test/y']), 201)['resource']['id'];
        $this->json($adm->post('/api/admin/purge', ['entity' => 'resources', 'ids' => [$r, $second]]));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM resources'));
    }

    public function testASubjectInUseStays(): void
    {
        $adm = $this->admin();
        $used = $this->subject($adm, 'ریاضی'); $empty = $this->subject($adm, 'خالی');
        $this->json($adm->post('/api/admin/exams', ['title' => 'x', 'examAt' => '2027-01-01T08:00:00Z', 'subjectId' => $used]), 201);
        $this->assertTrue($this->json($adm->post('/api/admin/purge/preview', ['entity' => 'subjects', 'ids' => [$used]]))['items'][0]['blocked']);
        $this->assertSame(409, $adm->post('/api/admin/purge', ['entity' => 'subjects', 'ids' => [$used], 'confirm' => 'ریاضی'])->status);
        $this->assertSame(409, $adm->post('/api/admin/purge', ['entity' => 'subjects', 'ids' => [$empty, $used], 'confirm' => 'حذف ۲'])->status);
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM subjects'));
        $this->json($adm->post('/api/admin/purge', ['entity' => 'subjects', 'ids' => [$empty]]));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM subjects'));
    }
}
