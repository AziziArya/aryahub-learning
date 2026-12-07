<?php
declare(strict_types=1);

use AryaHub\Modules\Admin\SiteStatus;

/** Admin learning aggregates and site status: access, no personal data, scrubbed log lines. */
final class AdminStatusTest extends ApiTestCase
{
    public function testLearningAggregatesNameNoStudent(): void
    {
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $s = $this->student('quiet@example.test', 'Quiet Person');
        $this->takeQuiz($s, $quiz, false);
        $l = $this->json($adm->get('/api/admin/analytics/learning'))['learning'];
        $this->assertSame(0, $l['hardest'][0]['pct'] ?? 0);
        $this->assertFalse(str_contains(json_encode($l), 'Quiet'));
        $this->assertFalse(str_contains(json_encode($l), 'userId'));
        $this->assertSame(403, $s->get('/api/admin/analytics/learning')->status);
        $this->assertSame(400, $adm->get('/api/admin/analytics/learning?days=0')->status);
    }

    public function testStatusIsForTheAdminAndSaysWhatIsMissing(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $this->assertSame(403, $s->get('/api/admin/status')->status);
        $d = $this->json($adm->get('/api/admin/status'));
        $this->assertSame([], $d['pendingMigrations']);
        $this->assertTrue($d['activeDay'] >= 1);
    }

    public function testLogLinesAreScrubbed(): void
    {
        $out = SiteStatus::scrub("Duplicate entry 'sara@example.test' for key at C:\\home\\site\\app\\File.php token 0123456789abcdef0123456789abcdef from bob@example.test");
        foreach (['sara', 'bob@', '0123456789abcdef', 'home'] as $no) { $this->assertFalse(str_contains($out, $no), $out); }
        $this->assertTrue(str_contains($out, 'Duplicate entry'));
    }
}
