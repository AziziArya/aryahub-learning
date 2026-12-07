<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Modules\Analytics\DatasetExporter;
use AryaHub\Modules\Feedback\SuggestionController;

/** Content suggestions: who sees what, the allowed status moves, and the rule that the written text goes nowhere else. */
final class SuggestionTest extends ApiTestCase
{
    private const SECRET = 'Zeppelin-quokka sentence that must stay private';
    private const NOTE = 'Marmalade-narwhal review note';

    public function testSubmitReviewAndApply(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $a = $this->student('a@example.test', 'Ada Lovelace'); $b = $this->student('b@example.test', 'Ben Taylor');
        $made = $this->json($a->post('/api/suggestions', ['kind' => 'wrong', 'targetType' => 'quiz', 'targetId' => $quiz, 'message' => self::SECRET]), 201)['suggestion'];
        $this->assertSame(['new', 'Networking basics'], [$made['status'], $made['targetTitle']]);
        $this->json($a->post('/api/suggestions', ['kind' => 'missing', 'targetType' => 'general', 'message' => 'A chapter is missing']), 201);

        $this->assertSame(2, count($this->json($a->get('/api/suggestions'))['suggestions']));
        $this->assertSame([], $this->json($b->get('/api/suggestions'))['suggestions'], 'only your own');
        $this->assertSame(403, $b->get('/api/admin/suggestions')->status);
        $this->assertSame(403, $b->patch('/api/admin/suggestions/' . $made['id'], ['status' => 'accepted'])->status);
        $list = $this->json($adm->get('/api/admin/suggestions?status=new'));
        $this->assertSame(2, $list['total']);

        $url = '/api/admin/suggestions/' . $made['id'];
        $this->assertSame(409, $adm->patch($url, ['status' => 'applied'])->status, 'applied only after accepted');
        $this->assertSame(200, $adm->patch($url, ['status' => 'accepted', 'note' => self::NOTE])->status);
        $this->assertSame(200, $adm->patch($url, ['status' => 'applied'])->status);
        $this->assertSame(409, $adm->patch($url, ['status' => 'rejected'])->status, 'applied is final');
        $mine = array_column($this->json($a->get('/api/suggestions'))['suggestions'], null, 'id')[$made['id']];
        $this->assertSame(['applied', self::NOTE], [$mine['status'], $mine['adminNote']]);

        // The text a person wrote is nowhere else.
        foreach (['analytics_events', 'audit_log', 'security_events', 'xp_events'] as $t) {
            $dump = json_encode($this->db->all("SELECT * FROM `$t`"), JSON_THROW_ON_ERROR);
            foreach ([self::SECRET, self::NOTE] as $text) { $this->assertNotContains($text, $dump, $t); }
        }
        foreach (array_keys(DatasetExporter::COLUMNS) as $ds) {
            $r = $adm->get("/api/admin/export/$ds?from=2026-05-01T00:00:00Z&to=2026-05-11T00:00:00Z&format=json");
            if ($r->status === 409) { continue; }
            foreach ([self::SECRET, self::NOTE] as $text) { $this->assertNotContains($text, $r->contents(), "export $ds"); }
        }

        // Deleting the author removes the suggestions.
        $this->assertSame(204, $adm->call('DELETE', '/api/admin/users/' . $this->userId('a@example.test'), ['confirmEmail' => 'a@example.test'])->status);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM content_suggestions'));
    }

    public function testTheAdminListFiltersPagesAndKeepsTheReply(): void
    {
        $adm = $this->admin(); $s = $this->student('a@example.test', 'Ada Lovelace');
        $ids = [];
        for ($i = 1; $i <= 3; $i++) {
            $this->freezeAt("2026-05-10 10:0$i:00");
            $ids[] = $this->json($s->post('/api/suggestions', ['kind' => 'suggestion', 'targetType' => 'general', 'message' => "Idea number $i"]), 201)['suggestion']['id'];
        }
        // Exactly what the page sends: an empty reply stays no reply, a written one is returned.
        $this->json($adm->patch('/api/admin/suggestions/' . $ids[0], ['status' => 'rejected', 'note' => '']));
        $this->json($adm->patch('/api/admin/suggestions/' . $ids[1], ['status' => 'accepted', 'note' => 'Next week']));

        $second = $this->json($adm->get('/api/admin/suggestions?page=2&pageSize=2'));
        $this->assertSame([3, 2, [$ids[0]]], [$second['total'], $second['page'], array_column($second['suggestions'], 'id')]);
        $this->assertSame(null, $second['suggestions'][0]['adminNote']);
        $accepted = $this->json($adm->get('/api/admin/suggestions?page=1&pageSize=20&status=accepted'));
        $this->assertSame([1, 'Next week'], [$accepted['total'], $accepted['suggestions'][0]['adminNote']]);
        $this->assertSame(400, $adm->get('/api/admin/suggestions?status=lost')->status);
    }

    public function testInputIsValidated(): void
    {
        $adm = $this->admin(); $s = $this->student('a@example.test', 'Ada Lovelace');
        $ok = ['kind' => 'suggestion', 'targetType' => 'general', 'message' => 'Please add more examples'];
        $this->assertSame(400, $s->post('/api/suggestions', array_merge($ok, ['kind' => 'rant']))->status);
        $this->assertSame(400, $s->post('/api/suggestions', array_merge($ok, ['targetType' => 'quiz']))->status, 'content needs its id');
        $this->assertSame(400, $s->post('/api/suggestions', $ok + ['targetId' => '00000000-0000-4000-8000-000000000000'])->status, 'general has none');
        $this->assertSame(404, $s->post('/api/suggestions', array_merge($ok, ['targetType' => 'resource', 'targetId' => '00000000-0000-4000-8000-000000000000']))->status);
        $this->assertSame(400, $s->post('/api/suggestions', array_merge($ok, ['message' => str_repeat('x', 1001)]))->status);
        $this->assertSame(401, $this->client()->post('/api/suggestions', $ok)->status);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM content_suggestions'));
        $this->assertSame(404, $adm->patch('/api/admin/suggestions/00000000-0000-4000-8000-000000000000', ['status' => 'accepted'])->status);
    }

    public function testBothPagesHaveAPersianMessageForTheRefusals(): void
    {
        $js = dirname(__DIR__) . '/public/assets/js/';
        foreach (['MIGRATION_PENDING', 'INVALID_STATUS_CHANGE'] as $code) {
            $this->assertSame(1, preg_match('/^    ' . $code . ": '\\p{Arabic}/mu", (string) file_get_contents($js . 'core/fa.js')), $code);
        }
        // The admin page shows the message itself; the student page lets the router's error screen do it.
        $this->assertContains('messageFor(error)', (string) file_get_contents($js . 'pages/admin/suggestions.js'));
        $this->assertContains('errorState({ error', (string) file_get_contents($js . 'main.js'));
    }

    public function testEverythingAnswersPendingUntilTheMigrationIsListed(): void
    {
        $row = $this->db->one('SELECT name, checksum, applied_at FROM schema_migrations WHERE name = ?', [SuggestionController::MIGRATION]);
        $this->assertTrue($row !== null, '011 is applied in the test database');
        $this->db->exec('DELETE FROM schema_migrations WHERE name = ?', [SuggestionController::MIGRATION]);
        $this->db->exec('RENAME TABLE content_suggestions TO content_suggestions_hidden');
        try {
            $this->boot();
            $adm = $this->admin(); $s = $this->student('a@example.test', 'Ada Lovelace');
            foreach ([$s->post('/api/suggestions', ['kind' => 'wrong', 'targetType' => 'general', 'message' => 'Something']), $s->get('/api/suggestions'), $adm->get('/api/admin/suggestions'),
                      $adm->patch('/api/admin/suggestions/00000000-0000-4000-8000-000000000000', ['status' => 'accepted'])] as $r) {
                $this->assertSame([409, 'MIGRATION_PENDING'], [$r->status, $r->decoded()['error']['code'] ?? '']);
            }
            $this->assertSame(204, $adm->call('DELETE', '/api/admin/users/' . $this->userId('a@example.test'), ['confirmEmail' => 'a@example.test'])->status, 'deleting a user does not touch the missing table');
        } finally {
            $this->db->exec('RENAME TABLE content_suggestions_hidden TO content_suggestions');
            $this->db->exec('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?,?,?)', [$row['name'], $row['checksum'], $row['applied_at']]);
        }
    }
}
