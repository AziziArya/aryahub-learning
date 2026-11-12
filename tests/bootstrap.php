<?php
declare(strict_types=1);

error_reporting(E_ALL);   // deprecations included: anything PHP 8.4 would flag fails the suite
ini_set('display_errors', '1');
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) { return false; }   // honour the @ operator
    throw new ErrorException($str, 0, $no, $file, $line);
});
require dirname(__DIR__) . '/app/autoload.php';

final class TestSkipped extends RuntimeException {}

final class AssertionFailed extends RuntimeException {}

abstract class TestCase
{
    public function setUp(): void {}
    public function tearDown(): void {}

    protected function skip(string $why): never { throw new TestSkipped($why); }
    protected function fail(string $m): never { throw new AssertionFailed($m); }
    protected function assertTrue(mixed $v, string $m = 'expected true'): void { if ($v !== true) { $this->fail($m . ' (got ' . var_export($v, true) . ')'); } }
    protected function assertFalse(mixed $v, string $m = 'expected false'): void { if ($v !== false) { $this->fail($m . ' (got ' . var_export($v, true) . ')'); } }
    protected function assertNull(mixed $v, string $m = 'expected null'): void { if ($v !== null) { $this->fail($m . ' (got ' . var_export($v, true) . ')'); } }
    protected function assertSame(mixed $expected, mixed $actual, string $m = ''): void
    {
        if ($expected !== $actual) { $this->fail(($m !== '' ? "$m: " : '') . 'expected ' . var_export($expected, true) . ' got ' . var_export($actual, true)); }
    }
    protected function assertContains(string $needle, string $haystack, string $m = ''): void
    {
        if (!str_contains($haystack, $needle)) { $this->fail(($m !== '' ? "$m: " : '') . "expected to find '$needle' in '" . substr($haystack, 0, 300) . "'"); }
    }
    protected function assertNotContains(string $needle, string $haystack, string $m = ''): void
    {
        if (str_contains($haystack, $needle)) { $this->fail(($m !== '' ? "$m: " : '') . "did not expect '$needle' in output"); }
    }
    /** @param class-string<Throwable> $class */
    protected function assertThrows(string $class, callable $fn, ?string $messageContains = null): Throwable
    {
        try { $fn(); } catch (Throwable $e) {
            if (!($e instanceof $class)) { $this->fail("expected $class, got " . get_class($e) . ': ' . $e->getMessage()); }
            if ($messageContains !== null && !str_contains($e->getMessage(), $messageContains)) { $this->fail("exception message '{$e->getMessage()}' lacks '$messageContains'"); }
            return $e;
        }
        $this->fail("expected $class, nothing was thrown");
    }
}

/** Shared test infrastructure: one connection per database, schema built once per run. */
final class Env
{
    private static ?\AryaHub\Database\Database $main = null;
    private static ?\AryaHub\Database\Database $scratch = null;

    public static function get(string $k): string
    {
        $v = getenv($k);
        if ($v === false || $v === '') {
            fwrite(STDERR, "Missing env $k. See docs/testing/README.md.\n");
            exit(2);
        }
        return $v;
    }

    /** @return array<string, mixed> */
    public static function dbConfig(string $nameVar): array
    {
        $name = self::get($nameVar);
        if (!str_contains(strtolower($name), 'test')) {
            fwrite(STDERR, "Refusing to run: $nameVar='$name' does not contain 'test' (the suite drops every table).\n");
            exit(2);
        }
        if (in_array(strtolower($name), \AryaHub\Core\Config::FORBIDDEN_DATABASES, true)) { exit(2); }
        return ['host' => self::get('TEST_DB_HOST'), 'port' => (int) (getenv('TEST_DB_PORT') ?: 3306), 'name' => $name, 'user' => self::get('TEST_DB_USER'), 'pass' => self::get('TEST_DB_PASS')];
    }

    public static function migrationsDir(): string { return dirname(__DIR__) . '/database/migrations'; }

    public static function db(): \AryaHub\Database\Database
    {
        if (self::$main === null) {
            self::$main = new \AryaHub\Database\Database(self::dbConfig('TEST_DB_NAME'));
            self::dropAll(self::$main);
            (new \AryaHub\Database\Migrator(self::$main, self::migrationsDir()))->run();
        }
        return self::$main;
    }

    /** A second, initially empty database for tests that build the schema themselves. */
    public static function scratch(): \AryaHub\Database\Database
    {
        self::$scratch ??= new \AryaHub\Database\Database(self::dbConfig('TEST_SCRATCH_DB'));
        self::dropAll(self::$scratch);
        return self::$scratch;
    }

    public static function dropAll(\AryaHub\Database\Database $db): void
    {
        $db->raw('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->all('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()') as $r) { $db->raw('DROP TABLE `' . $r['t'] . '`'); }
        $db->raw('SET FOREIGN_KEY_CHECKS = 1');
    }

    public static function truncateData(\AryaHub\Database\Database $db): void
    {
        $db->raw('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->all("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name NOT IN ('schema_migrations','schema_features')") as $r) { $db->raw('TRUNCATE TABLE `' . $r['t'] . '`'); }
        $db->raw('SET FOREIGN_KEY_CHECKS = 1');
    }

    public static function config(array $over = []): \AryaHub\Core\Config
    {
        return \AryaHub\Core\Config::fromArray($over + [
            'env' => 'test', 'app_url' => 'https://aryahub.test', 'db' => self::dbConfig('TEST_DB_NAME'),
            'app_secret' => str_repeat('s', 40), 'rate_limit_enabled' => true,
            'storage_path' => sys_get_temp_dir() . '/aryahub-test-storage', 'root' => dirname(__DIR__),
        ]);
    }
}

use AryaHub\Core\Logger;

/** Builds a Kernel around ad-hoc routes so pipeline behaviour can be tested without Stage 3 features. */
final class Harness
{
    /** @param list<array{0: string, 1: string, 2: callable, 3?: array<string, mixed>}> $routes */
    public static function kernel(array $routes = [], ?\AryaHub\Core\Config $cfg = null, ?\AryaHub\Http\SessionResolver $sessions = null): \AryaHub\Http\Kernel
    {
        $cfg ??= Env::config();
        $router = new \AryaHub\Http\Router();
        foreach ($routes as $r) { $router->add($r[0], $r[1], $r[2], $r[3] ?? []); }
        return new \AryaHub\Http\Kernel(
            $router, $sessions ?? new \AryaHub\Http\NullSessionResolver(), new \AryaHub\Security\RateLimiter(Env::db(), $cfg),
            new \AryaHub\Security\Csrf($cfg->secret()), $cfg, new Logger(sys_get_temp_dir() . '/aryahub-test-logs'), new \AryaHub\View\View(dirname(__DIR__) . '/templates'),
        );
    }

    /** @param array<string, string> $headers @param array<string, string> $cookies */
    public static function req(string $method, string $path, array $headers = [], string $body = '', array $cookies = [], string $ip = '203.0.113.7'): \AryaHub\Http\Request
    {
        return new \AryaHub\Http\Request($method, $path, [], array_change_key_case($headers, CASE_LOWER), $cookies, $body, $ip);
    }
}
