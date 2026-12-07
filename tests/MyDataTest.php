<?php
declare(strict_types=1);

/** "My data": own counts and copy, and deleting the own account. */
final class MyDataTest extends ApiTestCase
{
    public function testCountsAndCopyHoldOnlyTheCallersRowsAndNoSecrets(): void
    {
        $a = $this->student('mine@example.test'); $b = $this->student('other@example.test');
        $this->json($a->post('/api/workspace/notes', ['title' => 'Only mine']), 201);
        $this->json($b->post('/api/workspace/notes', ['title' => 'Somebody else']), 201);
        $this->assertSame(1, $this->json($a->get('/api/me/data'))['counts']['notes']);
        $copy = $this->json($a->get('/api/me/export'));
        $text = json_encode($copy);
        $this->assertTrue(str_contains($text, 'Only mine') && str_contains($text, 'mine@example.test'));
        foreach (['Somebody else', 'other@example.test', 'password', 'token', 'hash', '$argon', '$2y$'] as $no) { $this->assertFalse(str_contains($text, $no), $no); }
        $this->assertSame(401, $this->client()->get('/api/me/export')->status);
    }

    public function testDeletingMyAccountNeedsThePasswordAndRemovesIt(): void
    {
        $adm = $this->admin();
        $s = $this->client('198.51.100.7');
        $this->json($s->register('leaver@example.test', 'Lea Ver', 'a long enough passphrase'), 201);
        $this->json($s->post('/api/workspace/tasks', ['title' => 'x']), 201);
        $this->assertSame(403, $s->call('DELETE', '/api/me', ['password' => 'not it at all', 'confirm' => true])->status);
        $this->assertSame(400, $s->call('DELETE', '/api/me', ['password' => 'a long enough passphrase', 'confirm' => false])->status);
        $this->assertSame(1, $this->count("SELECT COUNT(*) FROM users WHERE email = 'leaver@example.test'"));
        $this->assertSame(204, $s->call('DELETE', '/api/me', ['password' => 'a long enough passphrase', 'confirm' => true])->status);
        $this->assertSame([0, 0], [$this->count("SELECT COUNT(*) FROM users WHERE email = 'leaver@example.test'"), $this->count('SELECT COUNT(*) FROM tasks')]);
        $this->assertSame(401, $s->get('/api/me/data')->status);
        $this->assertSame(409, $adm->call('DELETE', '/api/me', ['password' => 'whatever else', 'confirm' => true])->status, 'the admin stays');
    }
}
