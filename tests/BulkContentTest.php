<?php
declare(strict_types=1);

/** Changing several items together: all or nothing. */
final class BulkContentTest extends ApiTestCase
{
    public function testDeadlinesAndArchiving(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $make = fn(array $body): string => $this->json($adm->post('/api/admin/assignments', $body), 201)['assignment']['id'];
        $a = $make(['title' => 'A', 'dueAt' => '2026-12-20T10:00:00Z']);
        $b = $make(['title' => 'B']);
        $run = fn(array $body) => $adm->post('/api/admin/content/bulk', ['entity' => 'assignments', 'ids' => [$a, $b]] + $body);

        $this->assertSame(1, $this->json($run(['action' => 'shiftDays', 'days' => 2]))['changed']);
        $this->assertSame('2026-12-22 10:00:00.000', $this->db->value('SELECT due_at FROM assignments WHERE id = ?', [$a]));
        $this->assertSame(2, $this->json($run(['action' => 'setDate', 'date' => '2026-12-25T10:00:00Z']))['changed']);
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM assignments WHERE due_at = '2026-12-25 10:00:00.000'"));
        $this->json($run(['action' => 'publish']));
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM assignments WHERE status = 'published' AND assigned_at IS NOT NULL"));
        $this->json($run(['action' => 'archive']));
        $this->assertSame(2, $this->count("SELECT COUNT(*) FROM assignments WHERE status = 'archived' AND archived_at IS NOT NULL"));

        $missing = '00000000-0000-7000-8000-0000000000ff';
        $this->assertSame(404, $adm->post('/api/admin/content/bulk', ['entity' => 'assignments', 'action' => 'publish', 'ids' => [$a, $missing]])->status);
        $this->assertSame('archived', $this->db->value('SELECT status FROM assignments WHERE id = ?', [$a]), 'nothing is half done');
        $this->assertSame(400, $adm->post('/api/admin/content/bulk', ['entity' => 'subjects', 'action' => 'publish', 'ids' => [$a]])->status);
        $this->assertSame(403, $s->post('/api/admin/content/bulk', ['entity' => 'assignments', 'action' => 'publish', 'ids' => [$a]])->status);
    }
}
