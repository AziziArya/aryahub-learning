<?php
declare(strict_types=1);

/** The quick-add sheet sends the ordinary workspace requests: the server's rules are the same as for the full forms. */
final class QuickAddTest extends ApiTestCase
{
    public function testBlankItemsAreRefusedAndTheShortBodiesAreAccepted(): void
    {
        $s = $this->student();
        $this->assertSame(400, $s->post('/api/workspace/tasks', ['title' => '   ', 'priority' => 'normal', 'dueAt' => null])->status);
        $this->assertSame(400, $s->post('/api/workspace/goals', ['title' => ' ', 'targetValue' => 5])->status);
        $this->assertSame(400, $s->post('/api/workspace/goals', ['title' => 'x', 'targetValue' => 0])->status);
        $this->assertSame(400, $s->post('/api/workspace/notes', ['title' => '  ', 'content' => ''])->status);
        $this->json($s->post('/api/workspace/tasks', ['title' => 'a', 'priority' => 'high', 'dueAt' => '2026-12-08T20:29:00.000Z']), 201);
        $this->json($s->post('/api/workspace/goals', ['title' => 'b', 'targetValue' => 12, 'unit' => null, 'endAt' => null]), 201);
        $this->json($s->post('/api/workspace/notes', ['title' => 'c', 'content' => '']), 201);
        $this->assertSame(403, $s->post('/api/admin/subjects', ['name' => 'درس تازه'])->status, 'students cannot create subjects');
    }
}
