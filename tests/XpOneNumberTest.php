<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** The workspace and the progress page show the same experience total; the workspace's seven days are a separate, named figure. */
final class XpOneNumberTest extends ApiTestCase
{
    public function testWorkspaceAndProgressPageGiveTheSameTotalAfterOldPointsLeaveTheWindow(): void
    {
        $this->freezeAt('2026-05-01 10:00:00');
        $s = $this->student('xp@example.test');
        $finish = function (string $title) use ($s): void {
            $task = $this->json($s->post('/api/workspace/tasks', ['title' => $title]), 201)['task'];
            $this->json($s->patch("/api/workspace/tasks/{$task['id']}", ['status' => 'completed']));
        };
        $finish('Old');
        $this->freezeAt('2026-05-10 10:00:00');
        $finish('Recent');

        $page = $this->json($s->get('/api/gamification'))['gamification'];
        $workspace = $this->json($s->get('/api/workspace/progress?days=7'))['progress']['gamification'];
        $this->assertSame($page['xp'], $workspace['xp']);
        $this->assertTrue($workspace['xpInWindow'] > 0 && $workspace['xpInWindow'] < $workspace['xp'], 'real points older than a week are in the total only');
    }

    public function testBothPagesReadTheTotal(): void
    {
        $js = static fn(string $page): string => (string) file_get_contents(dirname(__DIR__) . "/public/assets/js/pages/student/$page.js");
        $this->assertTrue(str_contains($js('workspace'), 'faNumber(progress.gamification.xp)'));
        $this->assertTrue(str_contains($js('workspace'), 'fa.workspace.xpTotal'));
    }
}
