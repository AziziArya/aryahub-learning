<?php
declare(strict_types=1);

use AryaHub\Core\Clock;
use AryaHub\Core\Config;
use AryaHub\Core\Crypto;
use AryaHub\Core\Ids;
use AryaHub\Http\HttpException;
use AryaHub\Security\Cookies;
use AryaHub\Security\Csrf;
use AryaHub\Security\RateLimiter;
use AryaHub\View\View;

final class SecurityTest extends TestCase
{
    public function tearDown(): void { Clock::freeze(null); }

    private function prod(array $over = []): array
    {
        return $over + ['env' => 'production', 'app_url' => 'https://aryahub.ir', 'app_secret' => str_repeat('a1', 20), 'setup_token' => str_repeat('t', 30), 'db' => ['host' => 'localhost', 'name' => 'acct_learning', 'user' => 'acct_u', 'pass' => 'real-password']];
    }

    public function testConfigAcceptsAValidProductionFile(): void
    {
        $c = Config::fromArray($this->prod());
        $this->assertTrue($c->isProduction());
        $this->assertSame('https://aryahub.ir', $c->appUrl());
    }

    public function testConfigRefusesUnsafeProductionSettings(): void
    {
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['app_url' => 'http://aryahub.ir'])), 'https');
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['app_secret' => 'short'])), 'app_secret');
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['app_secret' => 'CHANGE_ME_' . str_repeat('x', 40)])), 'app_secret');
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['db' => ['host' => 'h', 'name' => 'n', 'user' => 'u', 'pass' => 'CHANGE_ME']])), 'CHANGE_ME');
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['setup_token' => 'tooshort'])), 'setup_token');
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['env' => 'staging'])), 'env');
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['app_url' => 'https://aryahub.ir/sub'])), 'app_url');
    }

    public function testConfigNeverAllowsTheProtectedExistingDatabase(): void
    {
        foreach (['aryahubi_comments', 'ARYAHUBI_COMMENTS'] as $name) {
            $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($this->prod(['db' => ['host' => 'localhost', 'name' => $name, 'user' => 'u', 'pass' => 'p']])), 'protected database');
        }
    }

    public function testConfigExampleCannotGoLiveUnedited(): void
    {
        $example = require dirname(__DIR__) . '/config/config.example.php';
        $this->assertThrows(InvalidArgumentException::class, fn() => Config::fromArray($example));
    }

    public function testNoCredentialsAreCommittedInTheRepository(): void
    {
        $hits = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = str_replace('\\', '/', $f->getPathname());   // the path filters below use '/', also on Windows
            if (!$f->isFile() || preg_match('#/(reference|_prework_unapproved|\.git|node_modules)/#', $p) || str_ends_with($p, 'SecurityTest.php') || !preg_match('/\.(php|sql|md|json|htaccess)$/', $p)) { continue; }
            if (preg_match('/(?<![A-Za-z_])(password|passwd|secret)[\'"]?\s*(=>|=)\s*[\'"](?!CHANGE_ME|\s*[\'"])[^\'"$]{6,}/i', (string) file_get_contents($p), $m)) { $hits[] = str_replace(str_replace('\\', '/', dirname(__DIR__)), '', $p) . ' -> ' . $m[0]; }
        }
        $this->assertSame([], array_values(array_filter($hits, fn($h) => !str_contains($h, 'tests/'))), 'possible credential in source');
        $this->assertFalse(is_file(dirname(__DIR__) . '/config/config.php'), 'config.php must not exist in the repository');
    }

    public function testCsrfTokensAreSignedBoundAndExpire(): void
    {
        $c = new Csrf(str_repeat('k', 32));
        $t = $c->issue('session-A', 100, 1000);
        $this->assertTrue($c->verify($t, 'session-A', 1050));
        $this->assertFalse($c->verify($t, 'session-B', 1050), 'a token from another session is useless');
        $this->assertFalse($c->verify($t, 'session-A', 1101), 'expired');
        $this->assertFalse($c->verify(null, 'session-A', 1050));
        $this->assertFalse($c->verify('garbage', '', 1050));
        $this->assertFalse($c->verify(substr($t, 0, -2) . 'zz', 'session-A', 1050), 'tampered signature');
        $this->assertFalse((new Csrf(str_repeat('x', 32)))->verify($t, 'session-A', 1050), 'a different secret cannot validate');
        [$p] = explode('.', $t);
        $this->assertFalse($c->verify($p . '.' . str_repeat('0', 64), 'session-A', 1050));
        $this->assertTrue($c->issue() !== $c->issue(), 'tokens are unique');
    }

    public function testCookieDefaultsAreSecure(): void
    {
        $dev = new Cookies(Config::fromArray($this->prod(['env' => 'development'])));
        $prod = new Cookies(Config::fromArray($this->prod()));
        $this->assertSame('ah_session', $dev->name('session'));
        $this->assertSame('__Host-ah_session', $prod->name('session'), '__Host- prefix: Secure, Path=/, no Domain enforced by the browser');
        $o = $prod->options(3600);
        $this->assertTrue($o['httponly']); $this->assertTrue($o['secure']); $this->assertSame('Lax', $o['samesite']); $this->assertSame('/', $o['path']);
        $this->assertFalse($dev->options(60)['secure'], 'plain-HTTP local development');
        $this->assertTrue($prod->expired()['expires'] < time());
    }

    public function testViewEscapesEverythingByDefault(): void
    {
        $dir = sys_get_temp_dir() . '/aryahub-views-' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents($dir . '/page.php', '<p><?= $e($v["name"]) ?></p><a title="<?= $e($v["name"]) ?>">x</a>');
        file_put_contents($dir . '/layout.php', '<main><?= $content ?></main><title><?= $e($v["name"]) ?></title>');
        $out = (new View($dir))->render('page', ['name' => '<script>alert(1)</script>"\'&']);
        $this->assertNotContains('<script>', $out);
        $this->assertContains('&lt;script&gt;alert(1)&lt;/script&gt;&quot;&apos;&amp;', $out);
        $this->assertSame(substr_count($out, '&lt;script&gt;'), 3, 'escaped in body, attribute and layout');
        array_map('unlink', glob($dir . '/*')); rmdir($dir);
    }

    public function testViewRejectsTemplateNamesThatEscapeTheDirectory(): void
    {
        $v = new View(dirname(__DIR__) . '/templates');
        foreach (['../config/config.example', '/etc/passwd', 'a/../../b', 'home.php', 'ho me', ''] as $bad) { $this->assertThrows(InvalidArgumentException::class, fn() => $v->render($bad), 'Invalid template'); }
        $this->assertThrows(RuntimeException::class, fn() => $v->render('does_not_exist'), 'not found');
    }

    public function testBuiltInTemplatesEscapeHostileData(): void
    {
        $v = new View(dirname(__DIR__) . '/templates');
        $out = $v->render('error', ['title' => '<img src=x onerror=1>', 'status' => 400, 'message' => '<script>x</script>', 'requestId' => '"><b>']);
        $this->assertNotContains('<script>', $out);
        $this->assertNotContains('<img src=x', $out);
        $this->assertNotContains('"><b>', $out);
        $setup = $v->render('setup', ['title' => 't', 'checks' => [['name' => '<i>n</i>', 'ok' => false, 'blocking' => true, 'detail' => '<b>d</b>']], 'pending' => ['<x>.sql'], 'result' => null, 'error' => '<u>e</u>', 'blocked' => false]);
        foreach (['<i>n</i>', '<b>d</b>', '<x>.sql', '<u>e</u>'] as $raw) { $this->assertNotContains($raw, $setup); }
    }

    public function testTokensAndIdsHaveEnoughEntropyAndShape(): void
    {
        $this->assertSame(43, strlen(Crypto::token(32)));
        $this->assertTrue(Crypto::token() !== Crypto::token());
        $this->assertSame(64, strlen(Crypto::sha256('x')));
        $this->assertTrue(Crypto::hmac('a', 'k1') !== Crypto::hmac('a', 'k2'));
        $id = Ids::uuidv7();
        $this->assertTrue(Ids::isUuid($id));
        $this->assertSame('7', $id[14], 'version 7');
        $this->assertTrue(in_array($id[19], ['8', '9', 'a', 'b'], true), 'RFC variant');
        $a = Ids::uuidv7(); usleep(2000); $b = Ids::uuidv7();
        $this->assertTrue($a < $b, 'ids sort by creation time');
        $this->assertFalse(Ids::isUuid("'; DROP TABLE users;--"));
    }

    public function testRateLimiterWindowsAndPurge(): void
    {
        $db = Env::db();
        Env::truncateData($db);
        $cfg = Env::config();
        $rl = new RateLimiter($db, $cfg);
        Clock::freeze(new DateTimeImmutable('2026-03-01 12:00:10', new DateTimeZone('UTC')));
        $rl->hit('r', '1.1.1.1', 2, 60); $rl->hit('r', '1.1.1.1', 2, 60);
        $e = $this->assertThrows(HttpException::class, fn() => $rl->hit('r', '1.1.1.1', 2, 60));
        $this->assertSame(429, $e->status);
        $this->assertSame('50', $e->headers['Retry-After'], 'seconds until the window rolls');
        Clock::freeze(new DateTimeImmutable('2026-03-01 12:01:00', new DateTimeZone('UTC')));
        $rl->hit('r', '1.1.1.1', 2, 60);   // new window: allowed again
        $rl->hit('other-rule', '1.1.1.1', 2, 60); $rl->hit('other-rule', '1.1.1.1', 2, 60);
        (new RateLimiter($db, Env::config(['rate_limit_enabled' => false])))->hit('r', '1.1.1.1', 0, 60);   // disabled: never throws
        Clock::freeze(new DateTimeImmutable('2026-03-05 00:00:00', new DateTimeZone('UTC')));
        $rl->purge();
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM rate_limits'), 'old windows are purged');
    }
}
