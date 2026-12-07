<?php
declare(strict_types=1);

use AryaHub\Core\Clock;
use AryaHub\Database\Backup;
use AryaHub\Database\Migrator;

final class BackupTest extends ApiTestCase
{
    private string $dir = '';

    public function setUp(): void { parent::setUp(); $this->dir = sys_get_temp_dir() . '/aryahub-backup-' . bin2hex(random_bytes(4)); }

    public function tearDown(): void
    {
        foreach (is_dir($this->dir) ? array_diff(scandir($this->dir), ['.', '..']) : [] as $f) { unlink($this->dir . '/' . $f); }
        if (is_dir($this->dir)) { rmdir($this->dir); }
        parent::tearDown();
    }

    public function testTheDumpRestoresIntoAnEmptyDatabase(): void
    {
        $this->student('backup@example.test', 'سارا محمدی');
        $s = $this->student('b2@example.test', "O'Brien \\ Test");
        $this->assertSame(201, $s->post('/api/workspace/notes', ['title' => 'یادداشت', 'content' => "line one\n-- @@\n'; DROP TABLE users; --"])->status);

        $r = (new Backup($this->db))->run($this->dir);
        $this->assertTrue($r['rows'] > 5 && $r['tables'] > 40);
        $this->assertContains('Require all denied', (string) file_get_contents($this->dir . '/.htaccess'));
        $sql = (string) gzdecode((string) file_get_contents($r['file']));
        $this->assertContains('-- end of backup', $sql);

        $counts = $this->count('SELECT COUNT(*) FROM users');
        $note = $this->db->value('SELECT content FROM notes');
        $names = $this->db->all('SELECT display_name FROM users ORDER BY id');
        $copy = Env::scratch();
        $mig = new Migrator($copy, Env::migrationsDir());
        foreach ($mig->statements($sql) as $statement) {
            if (str_contains($statement, 'DELIMITER')) { continue; }   // triggers: phpMyAdmin handles the delimiter, mysqli does not
            $copy->raw($statement);
        }
        $this->assertSame($counts, (int) $copy->value('SELECT COUNT(*) FROM users'));
        $this->assertSame($note, $copy->value('SELECT content FROM notes'));
        $this->assertSame($names, $copy->all('SELECT display_name FROM users ORDER BY id'));
        Env::dropAll($copy);
    }

    public function testOnlyTheNewestCopiesAreKept(): void
    {
        $backup = new Backup($this->db);
        Clock::freeze(new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')));
        for ($i = 0; $i < 4; $i++) { $r = $backup->run($this->dir, 2); Clock::advance('+1 day'); }
        $left = array_values(array_filter(scandir($this->dir), static fn(string $n): bool => str_ends_with($n, '.sql.gz')));
        $this->assertSame(['aryahub-20260103-000000.sql.gz', 'aryahub-20260104-000000.sql.gz'], $left);
        $this->assertSame(1, $r['removed']);
        $this->assertTrue(Backup::latest($this->dir) !== null);
        $this->assertNull(Backup::latest($this->dir . '/nothing'));
    }

    public function testTheScriptIsCommandLineOnly(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__) . '/bin/backup.php');
        $this->assertContains("require __DIR__ . '/_boot.php';", $script);
        $this->assertContains("PHP_SAPI !== 'cli'", (string) file_get_contents(dirname(__DIR__) . '/bin/_boot.php'));
    }
}
