<?php
declare(strict_types=1);

use AryaHub\App;
use AryaHub\Http\Request;
use AryaHub\Http\Response;

/** The app works both at the domain root (base '') and in a sub-folder (https://aryahub.ir/learning, base '/learning'). */
final class BasePathTest extends TestCase
{
    private function kernel(array $over = []): AryaHub\Http\Kernel { return App::build(Env::config($over), Env::db())['kernel']; }

    private function get(string $path, string $base, array $over = [], string $method = 'GET'): Response
    {
        return $this->kernel($over)->handle(new Request($method, $path, [], [], [], '', '203.0.113.7', $base));
    }

    private function root(): string { return dirname(__DIR__); }

    public function testBasePathComesFromTheFrontControllerUrl(): void
    {
        $this->assertSame('', Request::basePathFrom('/index.php'), 'installed at the domain root');
        $this->assertSame('', Request::basePathFrom(''));
        $this->assertSame('', Request::basePathFrom('index.php'));
        $this->assertSame('/learning', Request::basePathFrom('/learning/index.php'));
        $this->assertSame('/a/b', Request::basePathFrom('/a/b/index.php'));
        $this->assertSame('/learning', Request::basePathFrom('\\learning\\index.php'), 'Windows-style separators');
        $this->assertSame('', Request::basePathFrom('/le arning/index.php'), 'unexpected characters fall back to the root');
        $this->assertSame('', Request::basePathFrom('/x/../index.php'), 'dot segments are refused');
        $this->assertSame('', Request::basePathFrom('/le"arn/index.php'));
    }

    public function testOnlyTheInstallPrefixIsStripped(): void
    {
        $this->assertSame('/api/health', Request::stripBasePath('/learning/api/health', '/learning'));
        $this->assertSame('/', Request::stripBasePath('/learning/', '/learning'));
        $this->assertSame('/', Request::stripBasePath('/learning', '/learning'));
        $this->assertSame('/reset-password', Request::stripBasePath('/learning/reset-password', '/learning'));
        $this->assertSame('/learningx/api', Request::stripBasePath('/learningx/api', '/learning'), 'a longer folder name is not the prefix');
        $this->assertSame('/other/x', Request::stripBasePath('/other/x', '/learning'));
        $this->assertSame('/api/health', Request::stripBasePath('/api/health', ''), 'root install: nothing to strip');
    }

    public function testFromGlobalsUnderLearningAndAtTheRoot(): void
    {
        $saved = $_SERVER;
        try {
            $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/learning/api/health?x=1', 'SCRIPT_NAME' => '/learning/index.php', 'REMOTE_ADDR' => '203.0.113.9'];
            $r = Request::fromGlobals(Env::config());
            $this->assertSame('/api/health', $r->path);
            $this->assertSame('/learning', $r->basePath);

            $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/health', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '203.0.113.9'];
            $r = Request::fromGlobals(Env::config());
            $this->assertSame('/api/health', $r->path);
            $this->assertSame('', $r->basePath);
        } finally {
            $_SERVER = $saved;
        }
    }

    public function testShellUnderLearningPrefixesEveryAssetAndTellsTheScript(): void
    {
        $r = $this->get('/', '/learning');
        $this->assertSame(200, $r->status);
        $this->assertContains('<meta name="app-base" content="/learning">', $r->body);
        preg_match_all('#(?:href|src)="([^"?]+)(?:\?[^"]*)?"#', $r->body, $m);
        $this->assertTrue(count($m[1]) >= 6, 'expected 5 stylesheets and the module script');
        foreach ($m[1] as $url) {
            $this->assertTrue(str_starts_with($url, '/learning/assets/'), "asset outside the base: $url");
            $this->assertTrue(is_file($this->root() . '/public' . substr($url, strlen('/learning'))), "missing asset $url");
        }
    }

    public function testShellAtTheRootKeepsPlainPaths(): void
    {
        $body = $this->get('/', '')->body;
        $this->assertContains('<meta name="app-base" content="">', $body);
        $this->assertContains('src="/assets/js/main.js', $body);
        $this->assertNotContains('/learning', $body);
    }

    public function testResetPasswordPageWorksUnderLearning(): void
    {
        $r = $this->get('/reset-password', '/learning');
        $this->assertSame(200, $r->status);
        $this->assertContains('id="app"', $r->body);
        $this->assertContains('content="/learning"', $r->body);
        $this->assertSame(200, $this->get('/', '/learning', [], 'HEAD')->status, 'HEAD keeps working with a base');
    }

    public function testSetupFormsAndErrorPageFollowTheBase(): void
    {
        // Through the controller: the test database is not empty, so the page is "blocked" and shows no forms, but the layout still follows the base.
        $setup = $this->get('/setup', '/learning', ['setup_token' => str_repeat('t', 30)]);
        $this->assertSame(200, $setup->status);
        $this->assertContains('href="/learning/assets/foundation.css"', $setup->body);
        // The forms themselves: render the unblocked state (migrations done, no administrator yet) so both forms appear.
        $forms = (new AryaHub\View\View($this->root() . '/templates'))->render('setup', [
            'title' => 'Setup', 'checks' => [], 'pending' => [], 'result' => null, 'error' => null, 'notice' => null,
            'blocked' => false, 'needsAdmin' => true, 'base' => '/learning',
        ]);
        $this->assertContains('action="/learning/setup"', $forms);
        $this->assertContains('action="/learning/setup/admin"', $forms);
        $this->assertContains('href="/learning/assets/foundation.css"', $forms);

        $missing = $this->get('/no-such-page', '/learning');
        $this->assertSame(404, $missing->status);
        $this->assertContains('href="/learning/"', $missing->body);
        $this->assertContains('href="/"', $this->get('/no-such-page', '')->body, 'root install links to /');

        $api = $this->get('/api/nothing', '/learning');
        $this->assertSame(404, $api->status);
        $this->assertContains('application/json', $api->headers['Content-Type'], 'API errors stay JSON under the base');
    }

    public function testScriptsReachTheServerOnlyThroughTheBaseAwareClient(): void
    {
        $js = $this->root() . '/public/assets/js';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($js, FilesystemIterator::SKIP_DOTS));
        $n = 0;
        foreach ($files as $f) {
            if ($f->getExtension() !== 'js') { continue; }
            $n++;
            $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($js) + 1);
            $src = (string) file_get_contents($f->getPathname());
            if ($rel !== 'core/api.js') { $this->assertSame(0, preg_match('/\bfetch\s*\(/', $src), "$rel must call the server through core/api.js"); }
            $this->assertSame(0, preg_match('#[\'"`]/assets/#', $src), "$rel hard-codes /assets/");
            $this->assertSame(0, preg_match('#pathname\s*===?\s*[\'"]/#', $src), "$rel compares location.pathname with a root-absolute path");
            $this->assertSame(0, preg_match('~(replaceState|pushState|assign|replace)\([^)]*[\'"]/[#a-z]~', $src), "$rel navigates to a root-absolute URL");
        }
        $this->assertTrue($n > 10, 'scanned the frontend');
        $api = (string) file_get_contents("$js/core/api.js");
        $this->assertContains("from './base.js'", $api);
        $this->assertContains('withBase(', $api);
    }

    public function testStylesheetUrlsAreRelative(): void
    {
        foreach (glob($this->root() . '/public/assets/css/*.css') ?: [] as $f) {
            $css = (string) file_get_contents($f);
            $this->assertSame(0, preg_match('#url\(\s*[\'"]?/#', $css), basename($f) . ' must use relative url() so it works under /learning');
        }
        $this->assertContains('url("../fonts/Vazirmatn-Variable.woff2")', (string) file_get_contents($this->root() . '/public/assets/css/fonts.css'));
    }

    public function testWebFolderHtaccessKeepsItsProtections(): void
    {
        $h = (string) file_get_contents($this->root() . '/public/.htaccess');
        foreach (['Options -Indexes', 'DirectoryIndex index.php', 'RewriteBase /learning/', 'RewriteRule ^ index.php [L,QSA]', 'Require all denied', 'Deny from all'] as $line) {
            $this->assertContains($line, $h);
        }
        preg_match_all('#<FilesMatch "([^"]+)">(.*?)</FilesMatch>#s', $h, $blocks, PREG_SET_ORDER);
        $deny = array_values(array_map(static fn(array $b): string => $b[1], array_filter($blocks, static fn(array $b): bool => str_contains($b[2], 'Require all denied'))));
        $this->assertSame(['^(\.|root\.php$|root\.php\.example$)', '(?i)(\.(zip|bak[0-9]*|log|sql)|_log|-test\.php)$'], $deny, 'two deny blocks, same patterns');
        foreach ($blocks as $b) {
            if (!str_contains($b[2], 'Require all denied')) { $this->assertSame('\.(js|css)$', $b[1], 'the only other FilesMatch is the cache block'); }
        }
        $m = [1 => $deny];
        $denied = static function (string $name) use ($m): bool {
            foreach ($m[1] as $re) { if (preg_match('#' . str_replace('#', '\#', $re) . '#', $name) === 1) { return true; } }
            return false;
        };
        foreach (['.env', '.htaccess', 'root.php', 'root.php.example', 'public.zip', 'config.ZIP', 'x.bak', 'Request.php.bak2', 'error_log', 'app.log', 'dump.sql', 'db-test.php', 'home-test.php'] as $name) {
            $this->assertTrue($denied($name), "$name must be denied");
        }
        foreach (['index.php', 'main.js', 'fonts.css', 'foundation.css', 'Vazirmatn-Variable.woff2', 'OFL.txt', 'quiz-history.js'] as $name) {
            $this->assertFalse($denied($name), "$name must stay reachable");
        }
    }

    public function testScriptsAndStylesAreAlwaysRevalidated(): void
    {
        // Inner ES modules are imported without ?v=, and the host caches js/css for 7 days unless told otherwise.
        $h = (string) file_get_contents($this->root() . '/public/.htaccess');
        $this->assertSame(1, preg_match('#<IfModule mod_headers\.c>\s*<FilesMatch "([^"]+)">(.*?)</FilesMatch>\s*</IfModule>#s', $h, $m), 'cache block inside IfModule mod_headers.c');
        $this->assertContains('Header set Cache-Control "no-cache"', $m[2]);
        $this->assertContains('Header unset Expires', $m[2]);
        $this->assertNotContains('Require', $m[2], 'the cache block denies nothing');
        foreach (['main.js', 'common.js', 'components.css', 'fonts.css'] as $name) { $this->assertSame(1, preg_match('#' . $m[1] . '#', $name), "$name is revalidated"); }
        foreach (['index.php', 'Vazirmatn-Variable.woff2', 'main.json', 'x.css.map'] as $name) { $this->assertSame(0, preg_match('#' . $m[1] . '#', $name), "$name keeps the host default"); }
    }

    public function testPrivateFolderHtaccessDeniesEverything(): void
    {
        $h = (string) file_get_contents($this->root() . '/.htaccess');
        $this->assertContains('Require all denied', $h);
        $this->assertContains('Deny from all', $h);
        $this->assertNotContains('FilesMatch', $h, 'no exceptions: nothing in the project root is for the web');
    }

    public function testCookiesStayOnPathRootEvenUnderLearning(): void
    {
        // __Host- cookies (production) are only accepted with Path=/, so the install folder must never leak into the cookie path.
        $c = new AryaHub\Security\Cookies(Env::config());
        $this->assertSame('/', $c->options(60)['path']);
        $this->assertSame('/', $c->expired()['path']);
        $this->assertContains("'__Host-'", (string) file_get_contents($this->root() . '/app/src/Security/Cookies.php'));
    }

    public function testRootPointerExampleOnlyReturnsAPath(): void
    {
        $file = $this->root() . '/public/root.php.example';
        $src = (string) file_get_contents($file);
        $this->assertSame(1, preg_match('/^return\s/m', $src));
        $this->assertSame(0, preg_match('/(pass|secret|token|key)\s*[=\'"]/i', $src), 'a pointer, never a secret');
        $path = require $file;
        $this->assertTrue(is_string($path) && str_ends_with($path, '/AryaHubPrivate'), 'returns the private folder path');
    }
}
