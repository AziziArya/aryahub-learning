<?php
declare(strict_types=1);

/** The administrator types any subject or topic name: it is found or created, never refused. */
final class SubjectByNameTest extends ApiTestCase
{
    private function make(Client $adm, string $entity, array $body): array { return $this->json($adm->post("/api/admin/$entity", $body), 201)[rtrim($entity, 's')]; }

    public function testNewSubjectAndTopicAreCreatedWithTheItem(): void
    {
        $adm = $this->admin();
        $a = $this->make($adm, 'assignments', ['title' => 'One', 'subjectName' => 'زیست‌شناسی', 'topicName' => 'یاخته']);
        $this->assertSame('زیست‌شناسی', $this->db->value('SELECT name FROM subjects WHERE id = ?', [$a['subjectId']]));
        $this->assertSame('یاخته', $this->db->value('SELECT name FROM topics WHERE id = ?', [$a['topicId']]));
        $e = $this->make($adm, 'exams', ['title' => 'Mid', 'examAt' => '2026-12-20T08:00:00Z', 'subjectName' => '  زيست  شناسي ', 'topicName' => 'ياخته']);
        $r = $this->make($adm, 'resources', ['title' => 'Notes', 'resourceType' => 'text', 'subjectName' => 'زیستشناسی']);
        $this->assertSame([$a['subjectId'], $a['subjectId']], [$e['subjectId'], $r['subjectId']]);
        $this->assertSame($a['topicId'], $e['topicId']);
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM subjects'));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM topics'));
    }

    public function testNoSubjectIsFineAndATopicAloneGoesUnderGeneral(): void
    {
        $adm = $this->admin();
        $a = $this->make($adm, 'assignments', ['title' => 'Plain', 'subjectName' => null, 'topicName' => null]);
        $this->assertSame([null, null], [$a['subjectId'], $a['topicId']]);
        $this->assertSame(null, $this->make($adm, 'assignments', ['title' => 'Blank', 'subjectName' => '   '])['subjectId']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM subjects'));
        $b = $this->make($adm, 'assignments', ['title' => 'Topic only', 'topicName' => 'مرور']);
        $this->assertSame('عمومی', $this->db->value('SELECT name FROM subjects WHERE id = ?', [$b['subjectId']]));
        $t = $this->make($adm, 'topics', ['name' => 'Free', 'subjectName' => 'عمومی']);
        $this->assertSame($b['subjectId'], $t['subjectId']);
        $this->assertSame(400, $adm->post('/api/admin/topics', ['name' => 'No subject at all'])->status, 'the old contract stays');

        $edited = $this->json($adm->patch("/api/admin/assignments/{$b['id']}", ['subjectName' => 'تاریخ', 'topicName' => null]))['assignment'];
        $this->assertSame('تاریخ', $this->db->value('SELECT name FROM subjects WHERE id = ?', [$edited['subjectId']]));
        $this->assertSame(null, $edited['topicId']);
        $this->assertSame(null, $this->json($adm->patch("/api/admin/assignments/{$b['id']}", ['subjectName' => null]))['assignment']['subjectId']);
    }

    public function testImportCreatesNamesOnceAndSaysSo(): void
    {
        $adm = $this->admin();
        $table = "عنوان,درس,موضوع,مهلت\nالف,علوم اجتماعي,نقشه,1405/09/25\nب,علوم‌اجتماعی,نقشه,1405/09/26\nج,هنر,,دیروز\nد,,رنگ,\n";
        $preview = $this->json($adm->post('/api/admin/import', ['entity' => 'assignments', 'text' => $table]));
        $this->assertSame(['علوم اجتماعی', 'عمومی'], $preview['newSubjects']);
        $this->assertSame(['نقشه', 'رنگ'], $preview['newTopics']);
        $this->assertSame('علوم اجتماعی', $preview['rows'][0]['newSubject']);
        $this->assertSame(null, $preview['rows'][1]['newSubject']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM subjects'));
        $done = $this->json($adm->post('/api/admin/import', ['entity' => 'assignments', 'text' => $table, 'dryRun' => false, 'onlyValid' => true]));
        $this->assertSame(3, $done['counts']['created']);
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM subjects'), 'the broken row creates no subject');
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM topics'));
        $again = $this->json($adm->post('/api/admin/import', ['entity' => 'subjects', 'text' => "name\n  علوم   اجتماعي"]));
        $this->assertSame(1, $again['counts']['duplicate']);
    }

    public function testArchivedNameComesBackAndMergeMovesEverything(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $a = $this->make($adm, 'assignments', ['title' => 'A', 'subjectName' => 'ریاضیات', 'topicName' => 'کسر']);
        $b = $this->make($adm, 'assignments', ['title' => 'B', 'subjectName' => 'ریاضی', 'topicName' => 'کسر']);
        $c = $this->make($adm, 'assignments', ['title' => 'C', 'subjectName' => 'ریاضیات', 'topicName' => 'جبر']);
        $this->assertSame(403, $s->post("/api/admin/subjects/{$a['subjectId']}/merge", ['intoId' => $b['subjectId']])->status);
        $this->assertSame(400, $adm->post("/api/admin/subjects/{$a['subjectId']}/merge", ['intoId' => $a['subjectId']])->status);
        $this->json($adm->post("/api/admin/subjects/{$a['subjectId']}/merge", ['intoId' => $b['subjectId']]));
        $this->assertSame(3, $this->count('SELECT COUNT(*) FROM assignments WHERE subject_id = ?', [$b['subjectId']]));
        $this->assertSame($b['topicId'], $this->db->value('SELECT topic_id FROM assignments WHERE id = ?', [$a['id']]), 'the same topic is not duplicated');
        $this->assertSame($b['subjectId'], $this->db->value('SELECT subject_id FROM topics WHERE id = ?', [$c['topicId']]));
        $this->assertSame('archived', $this->db->value('SELECT status FROM subjects WHERE id = ?', [$a['subjectId']]));

        $this->make($adm, 'assignments', ['title' => 'D', 'subjectName' => 'ریاضیات']);
        $this->assertSame('active', $this->db->value('SELECT status FROM subjects WHERE id = ?', [$a['subjectId']]));
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM subjects'));
    }
}
