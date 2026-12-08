<?php
declare(strict_types=1);

use AryaHub\Database\Database;
use AryaHub\Database\Migrator;

final class MigrationTest extends TestCase
{
    private string $tmp = '';

    public function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/aryahub-mig-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    public function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $f) { unlink($f); }
        @rmdir($this->tmp);
    }

    private function real(): int { return count(array_filter(scandir(Env::migrationsDir()), fn($f) => preg_match('/^\d+_.+\.sql$/', $f) && !str_ends_with($f, '.optional.sql'))); }

    public function testAppliesAllMigrationsToAnEmptyDatabase(): void
    {
        $db = Env::scratch();
        $r = (new Migrator($db, Env::migrationsDir()))->run();
        $this->assertSame($this->real(), count($r['applied']));
        $this->assertSame(64, (int) $db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"), '58 domain tables (010 adds answer_saves, 011 content_suggestions, 012 temporary_passwords, 013 app_settings, 014 review_items and review_prefs, 015 task_plans, planner_prefs and planner_templates, 016 the four study group and weekly challenge tables, 017 content_files, 018 study_prefs and study_sessions, 019 study_mixes and study_plants) + schema_migrations + schema_features');
        $this->assertSame($this->real(), (int) $db->value('SELECT COUNT(*) FROM schema_migrations'));
        $this->assertTrue(isset($r['features']['integrity_triggers']), 'optional feature status is recorded');
    }

    public function testIsIdempotent(): void
    {
        $db = Env::scratch();
        $m = new Migrator($db, Env::migrationsDir());
        $m->run();
        $again = $m->run();
        $this->assertSame([], $again['applied']);
        $this->assertSame($this->real(), $again['already']);
        $this->assertSame($this->real(), (int) $db->value('SELECT COUNT(*) FROM schema_migrations'), 'no duplicate bookkeeping rows');
    }

    public function testDetectsEditsToAppliedMigrations(): void
    {
        $db = Env::scratch();
        file_put_contents($this->tmp . '/001_a.sql', "CREATE TABLE t1 (id INT) {{T}};\n");
        $m = new Migrator($db, $this->tmp);
        $m->run();
        file_put_contents($this->tmp . '/001_a.sql', "CREATE TABLE t1 (id BIGINT) {{T}};\n");
        $this->assertThrows(RuntimeException::class, fn() => $m->run(), 'modified after it was applied');
    }

    public function testFailedMigrationIsNeverRecordedAsApplied(): void
    {
        $db = Env::scratch();
        file_put_contents($this->tmp . '/001_ok.sql', "CREATE TABLE good (id INT) {{T}};\n");
        file_put_contents($this->tmp . '/002_bad.sql', "CREATE TABLE half (id INT) {{T}};\n-- @@\nCREATE TABLE broken (id INT, FOREIGN KEY (id) REFERENCES missing_table(id)) {{T}};\n");
        $e = $this->assertThrows(RuntimeException::class, fn() => (new Migrator($db, $this->tmp))->run(), '002_bad.sql failed at statement 2');
        $this->assertContains('cannot roll back DDL', $e->getMessage());
        $recorded = array_column($db->all('SELECT name FROM schema_migrations'), 'name');
        $this->assertSame(['001_ok.sql'], $recorded, 'the failed migration must not be recorded');
    }

    public function testStatementSplitterKeepsTriggerBodiesWhole(): void
    {
        $m = new Migrator(Env::scratch(), $this->tmp);
        $sql = "-- header comment\nCREATE TABLE a (id INT) {{T}};\n-- @@\n-- only a comment\n-- @@\nCREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW\nBEGIN\n  SET NEW.id = 1;\n  SET NEW.id = 2;\nEND;\n";
        $st = $m->statements($sql);
        $this->assertSame(2, count($st), 'comment-only chunks are dropped');
        $this->assertContains('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', $st[0], '{{T}} expands');
        $this->assertContains('SET NEW.id = 2;', $st[1], 'semicolons inside a trigger body survive');
    }

    public function testMigrationFilesAreContiguousAndUnique(): void
    {
        $nums = [];
        foreach (scandir(Env::migrationsDir()) as $f) { if (preg_match('/^(\d+)_.+\.sql$/', $f, $m)) { $nums[] = (int) $m[1]; } }
        sort($nums);
        $this->assertSame(range(1, count($nums)), $nums, 'migration numbers must be 1..N with no gaps or duplicates');
    }

    public function testDumpMatchesMigrationsAndPutsOptionalTriggersLast(): void
    {
        $dump = (new Migrator(Env::scratch(), Env::migrationsDir()))->dump();
        $this->assertContains('DELIMITER $$', $dump);
        $this->assertTrue(str_ends_with(trim($dump), 'DELIMITER ;'));
        foreach (glob(Env::migrationsDir() . '/*.sql') as $f) {
            if (str_ends_with($f, '.optional.sql')) { continue; }
            $this->assertContains("'" . basename($f) . "', '" . hash_file('sha256', $f) . "'", $dump, 'dump carries the same checksum the runner expects');
        }
        $this->assertTrue(strpos($dump, 'INSERT INTO schema_migrations') < strpos($dump, 'CREATE TRIGGER'), 'bookkeeping is written before the privilege-dependent triggers');
    }

    public function testDumpImportedWithTheMariaDbClientIsRecognisedByTheRunner(): void
    {
        $bin = trim((string) shell_exec('command -v mariadb || command -v mysql'));
        if ($bin === '') { $this->skip('no mariadb/mysql client binary'); }
        $db = Env::scratch();
        $cfg = Env::dbConfig('TEST_SCRATCH_DB');
        $file = $this->tmp . '/dump.sql';
        file_put_contents($file, (new Migrator($db, Env::migrationsDir()))->dump());
        $cmd = sprintf('%s -h%s -P%d -u%s %s < %s 2>&1', escapeshellarg($bin), escapeshellarg($cfg['host']), $cfg['port'], escapeshellarg($cfg['user']), escapeshellarg($cfg['name']), escapeshellarg($file));
        $out = shell_exec('MYSQL_PWD=' . escapeshellarg($cfg['pass']) . ' ' . $cmd);
        $out = preg_replace('/WARNING: option --ssl-verify-server-cert is disabled, because of an insecure passwordless login\.\s*/', '', (string) $out);
        $this->assertSame('', trim((string) $out), 'import produced errors: ' . $out);
        $r = (new Migrator($db, Env::migrationsDir()))->run();
        $this->assertSame([], $r['applied'], 'runner must see every migration as already applied after a phpMyAdmin-style import');
        $this->assertSame($this->real(), $r['already']);
    }

    public function testCommittedPhpMyAdminDumpIsNotStale(): void
    {
        $file = dirname(__DIR__) . '/database/dist/aryahub-schema.sql';
        $this->assertTrue(is_file($file), 'run: php bin/build-schema-dump.php');
        $this->assertSame((new Migrator(Env::scratch(), Env::migrationsDir()))->dump(), (string) file_get_contents($file), 'database/dist/aryahub-schema.sql is out of date: run php bin/build-schema-dump.php');
    }
}
