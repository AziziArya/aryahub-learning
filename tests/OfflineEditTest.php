<?php
declare(strict_types=1);

use AryaHub\Core\Clock;

/** The optional "ifUpdatedAt" check that keeps an edit written offline from overwriting a newer one. */
final class OfflineEditTest extends ApiTestCase
{
    public function testAnEditFromAnOlderCopyIsRefusedAndACurrentOneApplies(): void
    {
        Clock::freeze(new DateTimeImmutable('2026-12-07 10:00:00', new DateTimeZone('UTC')));
        $student = $this->student();
        foreach (['tasks' => 'task', 'notes' => 'note'] as $path => $key) {
            $made = $student->post("/api/workspace/$path", ['title' => 'first'], $student);
            $item = $this->json($made, 201)[$key];
            Clock::advance('+1 minute');
            $ok = $student->patch("/api/workspace/$path/{$item['id']}", ['title' => 'second', 'ifUpdatedAt' => $item['updatedAt']]);
            $this->assertSame(200, $ok->status);
            $stale = $student->patch("/api/workspace/$path/{$item['id']}", ['title' => 'third', 'ifUpdatedAt' => $item['updatedAt']]);
            $this->assertSame(409, $stale->status);
            $this->assertSame('EDIT_CONFLICT', $stale->decoded()['error']['code']);
            $this->assertSame('second', $this->db->value("SELECT title FROM $path WHERE id = ?", [$item['id']]), 'nothing was overwritten');
            $this->assertSame(200, $student->patch("/api/workspace/$path/{$item['id']}", ['title' => 'fourth'])->status, 'the check is optional');
            $this->assertSame(400, $student->patch("/api/workspace/$path/{$item['id']}", ['ifUpdatedAt' => $item['updatedAt']])->status, 'the check alone changes nothing');
            $other = $this->student("other-$path@example.test");
            $this->assertSame(404, $other->patch("/api/workspace/$path/{$item['id']}", ['title' => 'x', 'ifUpdatedAt' => 'anything'])->status, 'a foreign id stays invisible');
        }
        Clock::freeze(null);
    }
}
