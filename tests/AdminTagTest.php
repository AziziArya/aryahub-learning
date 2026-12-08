<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** The mark beside the administrator's name: the server says whose row it is, and only the administrator ever has it. */
final class AdminTagTest extends ApiTestCase
{
    public function testOnlyTheAdministratorsRowIsMarked(): void
    {
        $adm = $this->admin(); $s = $this->student(); $t = $this->student();
        $g = $this->json($adm->post('/api/study-groups', ['name' => 'Class']), 201);
        foreach ([$s, $t] as $c) { $this->json($c->post('/api/study-groups/join', ['code' => $g['code']])); }
        $members = $this->json($s->get("/api/study-groups/{$g['id']}"))['group']['members'];
        $marked = array_values(array_filter($members, static fn(array $m): bool => !empty($m['isAdmin'])));
        $this->assertSame(1, count($marked));
        $this->assertFalse($marked[0]['isMe']);
        foreach ($members as $m) { if ($m['isMe']) { $this->assertFalse(array_key_exists('isAdmin', $m), "a student's own row has no mark"); } }
    }

    public function testThePagesShowTheMarkOnlyThroughThatFlagOrTheAdminRole(): void
    {
        $js = static fn(string $f): string => (string) file_get_contents(dirname(__DIR__) . "/public/assets/js/$f");
        $this->assertTrue(str_contains($js('pages/student/groups.js'), 'm.isAdmin ? adminTag() : null'));
        $this->assertTrue(str_contains($js('ui/shell.js'), "state.user.role === 'admin' ? adminTag() : null"));
        $this->assertTrue(str_contains($js('core/fa.js'), "adminTag: 'ادمین'"));
    }
}
