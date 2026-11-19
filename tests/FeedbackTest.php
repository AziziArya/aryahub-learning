<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Core\Ids;

/** Bug reports and suggestions: validation, privacy (students see only their own), admin triage, audit, analytics. */
final class FeedbackTest extends ApiTestCase
{
    private const CATEGORIES = ['bug', 'content', 'quiz', 'design', 'feature_request', 'community', 'other'];

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function send(Client $c, array $over = [], int $status = 201): array
    {
        return $this->json($c->post('/api/feedback', $over + ['category' => 'bug', 'title' => 'Quiz freezes', 'message' => 'It stops at question 3.']), $status);
    }

    /** @return list<string> titles */
    private function titles(Client $c, string $path, string $key = 'feedback'): array { return array_column($this->json($c->get($path))[$key], 'title'); }

    public function testSubmissionsAreValidatedAndRecordedExactlyOnce(): void
    {
        $s = $this->student('a@example.test', 'Ada'); $anon = $this->client();
        $ref = Ids::uuidv7();
        $bad = [['category' => 'nope'], ['category' => null], ['title' => 'ab'], ['title' => '   ab   '], ['title' => str_repeat('x', 201)], ['message' => 'ab'], ['message' => str_repeat('x', 4001)],
                ['relatedType' => 'quiz'], ['relatedId' => $ref], ['relatedType' => 'Quiz', 'relatedId' => $ref], ['relatedType' => 'quiz', 'relatedId' => 'a b'], ['relatedType' => 'quiz', 'relatedId' => str_repeat('a', 65)],
                ['userId' => $ref], ['status' => 'resolved'], ['reviewedBy' => $ref]];
        foreach ($bad as $over) { $this->assertSame(400, $s->post('/api/feedback', $over + ['category' => 'bug', 'title' => 'Quiz freezes', 'message' => 'It stops at question 3.'])->status, json_encode($over)); }
        $this->assertSame(400, $s->post('/api/feedback', [])->status);
        $this->assertSame([0, 0], [$this->count('SELECT COUNT(*) FROM feedback'), $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'feedback_submitted'")], 'rejected input stores nothing and records no event');
        $this->assertSame(401, $anon->post('/api/feedback', ['category' => 'bug', 'title' => 'Quiz freezes', 'message' => 'It stops at question 3.'])->status);

        $f = $this->send($s, ['title' => '  Padded title  ', 'relatedType' => 'quiz', 'relatedId' => $ref])['feedback'];
        $this->assertTrue(Ids::isUuid($f['id']));
        $this->assertSame(['bug', 'Padded title', 'It stops at question 3.', 'quiz', $ref, 'open', null], [$f['category'], $f['title'], $f['message'], $f['relatedType'], $f['relatedId'], $f['status'], $f['reviewedAt']]);
        $this->assertFalse(array_key_exists('from', $f), 'a student never gets the reviewer view');
        $this->assertSame($this->userId('a@example.test'), $this->db->value('SELECT user_id FROM feedback WHERE id = ?', [$f['id']]), 'the author comes from the session');
        $meta = json_decode((string) $this->db->value("SELECT metadata FROM analytics_events WHERE event_name = 'feedback_submitted'"), true);
        $this->assertSame(['category' => 'bug'], $meta);
        foreach (self::CATEGORIES as $cat) { $this->assertSame($cat, $this->send($s, ['category' => $cat])['feedback']['category']); }
        $this->assertSame([8, 8], [$this->count('SELECT COUNT(*) FROM feedback'), $this->count("SELECT COUNT(*) FROM analytics_events WHERE event_name = 'feedback_submitted'")], 'one event per submission');
    }

    public function testStudentsOnlySeeTheirOwnFeedback(): void
    {
        $a = $this->student('a@example.test', 'Ada'); $b = $this->student('b@example.test', 'Ben'); $anon = $this->client();
        $this->send($a, ['title' => 'Ada first']); $this->send($a, ['title' => 'Ada second']); $this->send($b, ['title' => 'Ben only']);
        $mine = $this->json($a->get('/api/feedback'))['feedback'];
        $this->assertSame(2, count($mine));
        $this->assertSame(['Ada first', 'Ada second'], (function () use ($mine) { $t = array_column($mine, 'title'); sort($t); return $t; })());
        $this->assertSame(['Ben only'], $this->titles($b, '/api/feedback'));
        foreach ($mine as $row) { $this->assertFalse(array_key_exists('from', $row), 'no reviewer fields for students'); }
        $this->assertNotContains('Ben only', $a->get('/api/feedback')->body);
        $this->assertSame(401, $anon->get('/api/feedback')->status);
        foreach ([['GET', '/api/admin/feedback', null], ['PATCH', '/api/admin/feedback/' . Ids::uuidv7(), ['status' => 'resolved']]] as [$m, $p, $body]) {
            $this->assertSame(403, $a->call($m, $p, $body)->status, "a student must not triage: $m $p");
        }
    }

    public function testAdminTriageListsFiltersPagesAndShowsTheReporter(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $a = $this->student('a@example.test', 'Ada'); $b = $this->student('b@example.test', 'Ben');
        $first = $this->send($a, ['title' => 'First', 'category' => 'bug'])['feedback']['id'];
        $this->freezeAt('2026-05-01 10:05:00'); $this->send($b, ['title' => 'Second', 'category' => 'quiz']);
        $this->freezeAt('2026-05-01 10:10:00'); $this->send($a, ['title' => 'Third', 'category' => 'bug']);

        $list = $this->json($adm->get('/api/admin/feedback'));
        $this->assertSame([3, 1, 25, ['Third', 'Second', 'First']], [$list['total'], $list['page'], $list['pageSize'], array_column($list['feedback'], 'title')], 'newest first');
        $this->assertSame(['Ada', 'Ben', 'Ada'], array_map(fn($f) => $f['from']['displayName'], $list['feedback']), 'the admin sees who wrote each entry');
        $this->assertNotContains('example.test', $adm->get('/api/admin/feedback')->body, 'triage shows names, never emails');
        $this->assertNotContains((string) $this->db->value('SELECT analytics_id FROM users WHERE email = ?', ['a@example.test']), $adm->get('/api/admin/feedback')->body);

        $p1 = $this->json($adm->get('/api/admin/feedback?pageSize=2')); $p2 = $this->json($adm->get('/api/admin/feedback?pageSize=2&page=2'));
        $this->assertSame([3, ['Third', 'Second'], ['First']], [$p1['total'], array_column($p1['feedback'], 'title'), array_column($p2['feedback'], 'title')]);
        $this->assertSame(['Second'], $this->titles($adm, '/api/admin/feedback?category=quiz'));
        $this->assertSame(['Third', 'First'], $this->titles($adm, '/api/admin/feedback?category=bug'));
        $this->assertSame(3, count($this->json($adm->get('/api/admin/feedback?status=open'))['feedback']));
        $this->assertSame([], $this->titles($adm, '/api/admin/feedback?status=resolved'));
        foreach (['status=bogus', 'category=bogus', 'pageSize=101', 'pageSize=0', 'page=0', 'foo=1'] as $qs) { $this->assertSame(400, $adm->get("/api/admin/feedback?$qs")->status, $qs); }

        $this->freezeAt('2026-05-01 10:20:00');
        $this->assertSame('reviewing', $this->json($adm->patch("/api/admin/feedback/$first", ['status' => 'reviewing']))['feedback']['status']);
        $this->freezeAt('2026-05-01 10:21:00');
        $this->assertSame(['id' => $first, 'status' => 'resolved'], $this->json($adm->patch("/api/admin/feedback/$first", ['status' => 'resolved']))['feedback']);
        $this->assertSame(['First'], $this->titles($adm, '/api/admin/feedback?status=resolved'));
        $mine = array_column($this->json($a->get('/api/feedback'))['feedback'], null, 'id')[$first];
        $this->assertSame(['resolved', '2026-05-01T10:21:00.000Z'], [$mine['status'], $mine['reviewedAt']], 'the author sees the outcome');
        $row = $this->db->one('SELECT reviewed_by, status FROM feedback WHERE id = ?', [$first]);
        $this->assertSame([$this->userId('admin@example.test'), 'resolved'], [$row['reviewed_by'], $row['status']]);
    }

    public function testTriageIsValidatedAuditedAndAdminOnly(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $adm = $this->admin(); $a = $this->student('a@example.test'); $anon = $this->client();
        $id = $this->send($a)['feedback']['id'];
        $this->assertSame(401, $anon->patch("/api/admin/feedback/$id", ['status' => 'resolved'])->status);
        $this->assertSame(403, $a->patch("/api/admin/feedback/$id", ['status' => 'resolved'])->status);
        $this->assertSame(401, $anon->get('/api/admin/feedback')->status);
        $this->assertSame('open', $this->db->value('SELECT status FROM feedback WHERE id = ?', [$id]), "the author cannot close their own report");

        foreach ([[], ['status' => 'done'], ['status' => 'resolved', 'extra' => 1], ['status' => 'resolved', 'reviewedBy' => 'x']] as $bad) { $this->assertSame(400, $adm->patch("/api/admin/feedback/$id", $bad)->status, json_encode($bad)); }
        $this->assertSame(400, $adm->patch('/api/admin/feedback/not-a-uuid', ['status' => 'resolved'])->status);
        $this->assertSame(404, $adm->patch('/api/admin/feedback/' . Ids::uuidv7(), ['status' => 'resolved'])->status);
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM audit_log WHERE action = 'feedback.status_changed'"), 'failed triage is not audited');

        $this->freezeAt('2026-05-01 10:05:00'); $this->assertSame(200, $adm->patch("/api/admin/feedback/$id", ['status' => 'reviewing'])->status);
        $this->freezeAt('2026-05-01 10:06:00'); $this->assertSame(200, $adm->patch("/api/admin/feedback/$id", ['status' => 'dismissed'])->status);
        $this->freezeAt('2026-05-01 10:07:00'); $this->assertSame(200, $adm->patch("/api/admin/feedback/$id", ['status' => 'open'])->status, 'a report can be reopened');
        $rows = $this->db->all("SELECT metadata FROM audit_log WHERE entity_id = ? AND action = 'feedback.status_changed' ORDER BY created_at, id", [$id]);
        $this->assertSame([['from' => 'open', 'to' => 'reviewing'], ['from' => 'reviewing', 'to' => 'dismissed'], ['from' => 'dismissed', 'to' => 'open']], array_map(fn($r) => json_decode((string) $r['metadata'], true), $rows));
        $this->assertSame($this->userId('admin@example.test'), $this->db->value("SELECT actor_user_id FROM audit_log WHERE entity_id = ? AND action = 'feedback.status_changed' ORDER BY created_at DESC, id DESC LIMIT 1", [$id]));
    }
}
