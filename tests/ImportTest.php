<?php
declare(strict_types=1);

use AryaHub\Core\Jalali;
use AryaHub\Modules\Academic\ImportService;

/** Bulk entry: dates, tables, JSON from a chatbot, per-row problems, duplicates. */
final class ImportTest extends ApiTestCase
{
    private function import(Client $c, array $body): array { return $this->json($c->post('/api/admin/import', $body)); }

    public function testJalaliDays(): void
    {
        $this->assertSame([2026, 12, 11], Jalali::toGregorian(1405, 9, 20));
        $this->assertSame([2025, 3, 20], Jalali::toGregorian(1403, 12, 30));
        $this->assertSame(null, Jalali::toGregorian(1404, 12, 30));
        $this->assertSame('2026-12-11 20:29:00.000', Jalali::tehranToDb('۱۴۰۵/۰۹/۲۰', '', '23:59'));
        $this->assertSame('2026-12-11 05:00:00.000', Jalali::tehranToDb('2026-12-11 08:30'));
        $this->assertSame(null, Jalali::tehranToDb('1405/07/31'));
        // every day of two centuries follows the one before it
        $previous = null;
        $broken = 0;
        for ($y = 1300; $y <= 1499; $y++) {
            for ($m = 1; $m <= 12; $m++) {
                for ($d = 1; $d <= 31; $d++) {
                    $g = Jalali::toGregorian($y, $m, $d);
                    if ($g === null) { continue; }
                    $day = (int) floor(gmmktime(12, 0, 0, $g[1], $g[2], $g[0]) / 86400);   // floor: days before 1970 are negative
                    if ($previous !== null && $day !== $previous + 1) { $broken++; }
                    $previous = $day;
                }
            }
        }
        $this->assertSame(0, $broken);
    }

    public function testSampleFilesAreReadBack(): void
    {
        $adm = $this->admin();
        $this->import($adm, ['entity' => 'subjects', 'text' => ImportService::template('subjects'), 'dryRun' => false]);
        foreach (ImportService::ENTITIES as $entity) {
            $res = $adm->get("/api/admin/import/template/$entity");
            $this->assertSame(200, $res->status);
            $r = $this->import($adm, ['entity' => $entity, 'text' => $res->contents()]);
            $this->assertSame([], $r['ignored'], $entity);
            $this->assertSame(0, $r['counts']['invalid'], $entity . json_encode($r['rows']));
        }
        $this->assertSame(404, $adm->get('/api/admin/import/template/users')->status);
    }

    public function testExcelPastePreviewErrorsAndDuplicates(): void
    {
        $adm = $this->admin();
        $this->import($adm, ['entity' => 'subjects', 'text' => "نام\nریاضی", 'dryRun' => false]);
        $table = "عنوان\tدرس\tمهلت\tرنگ\nالف\tریاضی\t۱۴۰۵/۰۹/۲۵\tx\nب\tشیمی\t1405/09/25\t\nج\t\tفردا\t\nالف\tریاضی\t1405/09/25\t";
        $r = $this->import($adm, ['entity' => 'assignments', 'text' => $table]);
        $this->assertSame(['total' => 4, 'ready' => 2, 'invalid' => 1, 'duplicate' => 1, 'created' => 0], $r['counts']);
        $this->assertSame(['رنگ'], $r['ignored']);
        $this->assertSame('شیمی', $r['rows'][1]['newSubject']);
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM subjects'), 'a preview creates nothing');
        $this->assertSame(['field' => 'dueDate', 'code' => 'BAD_DATE', 'value' => 'فردا'], $r['rows'][2]['errors'][0]);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM assignments'));

        $refused = $adm->post('/api/admin/import', ['entity' => 'assignments', 'text' => $table, 'dryRun' => false, 'status' => 'published']);
        $this->assertSame('IMPORT_HAS_ERRORS', $this->json($refused, 422)['error']['code']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM assignments'));
        $done = $this->import($adm, ['entity' => 'assignments', 'text' => $table, 'dryRun' => false, 'onlyValid' => true, 'status' => 'published']);
        $this->assertSame(2, $done['counts']['created']);
        $this->assertSame(2, $this->count('SELECT COUNT(*) FROM subjects'));
        $this->assertSame('2026-12-16 20:29:00.000', $this->db->value("SELECT due_at FROM assignments WHERE title = 'الف'"));
        $this->assertSame(0, $this->import($adm, ['entity' => 'assignments', 'text' => $table])['counts']['ready'], 'running it again creates nothing');
    }

    public function testChatbotJsonWithSeveralKinds(): void
    {
        $adm = $this->admin();
        $text = "حتماً:\n```json\n{“schema”: “aryahub.content.v1”, \"subjects\": [{\"name\": \"علوم\"}], \"topics\": [{\"subject\": \"علوم\", \"name\": \"یاخته\"}],\n\"exams\": [{\"title\": \"میان‌ترم\", \"subject\": \"علوم\", \"topic\": \"یاخته\", \"date\": \"1405/10/10\", \"duration\": 45,}],\n\"resources\": [{\"title\": \"فیلم\", \"type\": \"لینک\", \"url\": \"javascript:alert(1)\"}]}\n```";
        $r = $this->import($adm, ['text' => $text, 'dryRun' => false, 'onlyValid' => true]);
        $this->assertSame(3, $r['counts']['created'], json_encode($r['rows']));
        $this->assertSame('BAD_URL', $r['rows'][3]['errors'][0]['code']);
        $this->assertSame(45, (int) $this->db->value('SELECT duration_minutes FROM exams'));
        $this->assertSame(2, $this->import($adm, ['entity' => 'subjects', 'text' => '[{"name":"هنر"},{"name":"ورزش"}]'])['counts']['ready']);
    }

    public function testRefusals(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $this->assertSame(403, $s->post('/api/admin/import', ['text' => 'x'])->status);
        $this->assertSame('IMPORT_NEEDS_KIND', $this->json($adm->post('/api/admin/import', ['text' => "name\nx"]), 422)['error']['code']);
        $this->assertSame('IMPORT_NO_HEADER', $this->json($adm->post('/api/admin/import', ['entity' => 'exams', 'text' => "a,b\n1,2"]), 422)['error']['code']);
        $this->assertSame('IMPORT_UNREADABLE', $this->json($adm->post('/api/admin/import', ['entity' => 'exams', 'text' => '{broken']), 422)['error']['code']);
        $many = "name\n" . implode("\n", range(1, 501));
        $this->assertSame('IMPORT_TOO_MANY', $this->json($adm->post('/api/admin/import', ['entity' => 'subjects', 'text' => $many]), 422)['error']['code']);
    }
}
