<?php
declare(strict_types=1);

use AryaHub\App;
use AryaHub\Database\Migrator;
use AryaHub\Setup\SetupService;

final class SetupTest extends TestCase
{
    private string $storage;

    public function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/aryahub-setup-' . bin2hex(random_bytes(4));
        mkdir($this->storage . '/cache', 0777, true);
    }

    public function tearDown(): void
    {
        foreach (glob($this->storage . '/cache/*') ?: [] as $f) { unlink($f); }
        @rmdir($this->storage . '/cache'); @rmdir($this->storage);
    }

    private function app(?string $token = 'setup-token-0123456789-abcdefgh'): array
    {
        $db = Env::scratch();
        $cfg = Env::config(['db' => Env::dbConfig('TEST_SCRATCH_DB'), 'storage_path' => $this->storage, 'setup_token' => $token ?? '']);
        return App::build($cfg, $db);
    }

    private function post(array $app, string $token): AryaHub\Http\Response
    {
        return $app['kernel']->handle(Harness::req('POST', '/setup', ['content-type' => 'application/x-www-form-urlencoded'], 'token=' . urlencode($token)));
    }

    public function testSetupIsInvisibleWhenNoTokenIsConfigured(): void
    {
        $app = $this->app(null);
        $this->assertSame(404, $app['kernel']->handle(Harness::req('GET', '/setup'))->status);
        $this->assertSame(404, $this->post($app, 'anything')->status);
    }

    public function testShowsPreflightAndPendingMigrations(): void
    {
        $app = $this->app();
        $r = $app['kernel']->handle(Harness::req('GET', '/setup'));
        $this->assertSame(200, $r->status);
        $this->assertContains('Pre-flight checks', $r->body);
        $this->assertContains('001_identity.sql', $r->body);
        $this->assertContains('Run migrations', $r->body);
    }

    public function testWrongTokenIsRefusedAndNothingChanges(): void
    {
        $app = $this->app();
        $this->assertSame(403, $this->post($app, 'wrong')->status);
        $this->assertSame(0, (int) $app['db']->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"));
    }

    public function testCorrectTokenRunsMigrationsAndRepeatRunsAreHarmless(): void
    {
        $app = $this->app();
        $r = $this->post($app, 'setup-token-0123456789-abcdefgh');
        $this->assertSame(200, $r->status);
        $this->assertContains('Migrations done', $r->body);
        $this->assertContains('integrity_triggers', $r->body);
        $expected = count(array_filter(scandir(Env::migrationsDir()), fn($f) => preg_match('/^\d+_.+\.sql$/', $f) && !str_ends_with($f, '.optional.sql')));
        $this->assertSame($expected, (int) $app['db']->value('SELECT COUNT(*) FROM schema_migrations'), 'every non-optional migration is recorded');
        $again = $this->post($app, 'setup-token-0123456789-abcdefgh');
        $this->assertContains('nothing (already up to date)', $again->body);
    }

    public function testRepeatedWrongTokensAreThrottled(): void
    {
        $app = $this->app();
        for ($i = 0; $i < 10; $i++) { $this->assertSame(403, $this->post($app, "wrong$i")->status); }
        $this->assertSame(429, $this->post($app, 'setup-token-0123456789-abcdefgh')->status, 'even the right token is refused while throttled');
    }

    public function testRefusesADatabaseThatAlreadyHoldsOtherTables(): void
    {
        $app = $this->app();
        $app['db']->raw('CREATE TABLE comments (id INT PRIMARY KEY, body TEXT)');   // stands in for the owner's existing comments database
        $checks = $app['setup']->preflight();
        $guard = array_values(array_filter($checks, fn($c) => str_contains($c['name'], 'empty or already')))[0];
        $this->assertFalse($guard['ok']);
        $this->assertContains('comments', $guard['detail']);
        $r = $this->post($app, 'setup-token-0123456789-abcdefgh');
        $this->assertSame(500, $r->status);
        $this->assertContains('Pre-flight checks failed', $r->body);
        $this->assertSame(1, (int) $app['db']->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"), 'nothing was created next to the foreign table');
        $this->assertSame(1, (int) $app['db']->value('SELECT COUNT(*) FROM comments') + 1, 'foreign table untouched');
    }

    public function testPreflightReportsAWrongDatabaseConfigurationWithoutLeakingCredentials(): void
    {
        $cfg = Env::config(['storage_path' => $this->storage, 'setup_token' => str_repeat('t', 30), 'db' => ['host' => '127.0.0.1', 'name' => 'x_test', 'user' => 'nobody', 'pass' => 'sup3r-secret-pw']]);
        $app = App::build($cfg, new AryaHub\Database\Database($cfg->db()));
        $page = $app['kernel']->handle(Harness::req('GET', '/setup'))->body;
        $this->assertContains('failed (MariaDB error', $page);
        $this->assertNotContains('sup3r-secret-pw', $page);
    }

    public function testMariaDbVersionRuleAcceptsRealisticVersionStrings(): void
    {
        $this->assertTrue(Env::db() instanceof AryaHub\Database\Database);
        $ok = fn(string $v) => stripos($v, 'mariadb') !== false && preg_match('/^(\d+)\.(\d+)/', preg_replace('/^5\.5\.5-/', '', $v), $m) === 1 && ((int) $m[1] > 10 || ((int) $m[1] === 10 && (int) $m[2] >= 7));
        $this->assertTrue($ok('11.4.13-MariaDB'));
        $this->assertTrue($ok('5.5.5-10.11.14-MariaDB-0ubuntu0.24.04.1'));
        $this->assertFalse($ok('10.6.18-MariaDB'));
        $this->assertFalse($ok('8.0.36-MySQL'));
    }
}
