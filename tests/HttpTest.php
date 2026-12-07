<?php
declare(strict_types=1);

use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Router;
use AryaHub\Http\SessionResolver;

final class HttpTest extends TestCase
{
    public function setUp(): void { Env::truncateData(Env::db()); }

    private function ok(): callable { return static fn(): Response => Response::json(['ok' => true]); }

    public function testJsonRequestParsing(): void
    {
        $r = Harness::req('POST', '/x', ['content-type' => 'application/json; charset=utf-8'], '{"a":1}');
        $this->assertSame(['a' => 1], $r->json());
        $this->assertSame([], Harness::req('POST', '/x')->json(), 'empty body is an empty object');
        $this->assertSame(415, $this->assertThrows(HttpException::class, fn() => Harness::req('POST', '/x', ['content-type' => 'text/plain'], '{"a":1}')->json())->status);
        $this->assertSame(400, $this->assertThrows(HttpException::class, fn() => Harness::req('POST', '/x', ['content-type' => 'application/json'], '{bad')->json())->status);
        $this->assertSame(413, $this->assertThrows(HttpException::class, fn() => Harness::req('POST', '/x', ['content-type' => 'application/json'], str_repeat('a', 1_048_577))->json())->status);
    }

    public function testFormParsingOnlyForUrlencoded(): void
    {
        $this->assertSame(['a' => 'b c'], Harness::req('POST', '/x', ['content-type' => 'application/x-www-form-urlencoded'], 'a=b+c')->form());
        $this->assertSame([], Harness::req('POST', '/x', ['content-type' => 'application/json'], 'a=b')->form());
    }

    public function testResponseHelpers(): void
    {
        $j = Response::json(['a' => 'é/😀']);
        $this->assertSame('{"a":"é/😀"}', $j->body, 'unicode and slashes are not escaped');
        $this->assertContains('application/json', $j->headers['Content-Type']);
        $this->assertSame(204, Response::noContent()->status);
        $this->assertContains('text/html', Response::html('<p>')->headers['Content-Type']);
        $this->assertSame('/dashboard', Response::redirect('/dashboard')->headers['Location']);
        foreach (['https://evil.test', '//evil.test', "/x\r\nSet-Cookie: a=b", 'javascript:alert(1)'] as $bad) {
            $this->assertThrows(InvalidArgumentException::class, fn() => Response::redirect($bad));
        }
    }

    public function testRouterMatchesParamsAndReportsNotFoundAndMethodNotAllowed(): void
    {
        $r = new Router();
        $r->add('GET', '/a/{id}/b/{n}', $this->ok());
        $m = $r->match('GET', '/a/7/b/x');
        $this->assertSame(['id' => '7', 'n' => 'x'], $m['params']);
        $this->assertSame(404, $this->assertThrows(HttpException::class, fn() => $r->match('GET', '/nope'))->status);
        $this->assertSame(404, $this->assertThrows(HttpException::class, fn() => $r->match('GET', '/a/7/b/x/extra'))->status);
        $e = $this->assertThrows(HttpException::class, fn() => $r->match('POST', '/a/7/b/x'));
        $this->assertSame(405, $e->status);
        $this->assertSame('GET', $e->headers['Allow']);
    }

    public function testHeadRequestsMirrorGetWithoutABody(): void
    {
        $k = Harness::kernel([['GET', '/open', $this->ok(), ['auth' => 'none']], ['GET', '/secret', $this->ok()]]);
        $r = $k->handle(Harness::req('HEAD', '/open'));
        $this->assertSame(200, $r->status);
        $this->assertSame('', $r->body);
        $this->assertSame(401, $k->handle(Harness::req('HEAD', '/secret'))->status, 'HEAD cannot bypass authorization');
    }

    public function testRoutesAreDenyByDefault(): void
    {
        $k = Harness::kernel([['GET', '/secret', $this->ok()], ['GET', '/open', $this->ok(), ['auth' => 'none']]]);
        $this->assertSame(401, $k->handle(Harness::req('GET', '/secret'))->status, 'no option declared => requires a session');
        $this->assertSame(200, $k->handle(Harness::req('GET', '/open'))->status);
    }

    public function testAdminRoutesNeedTheAdminRoleOnTheServer(): void
    {
        $resolver = new class implements SessionResolver {
            public ?Principal $p = null;
            public function resolve(Request $req): ?Principal { return $this->p; }
            public function refusal(Request $req): AryaHub\Http\HttpException { return AryaHub\Http\HttpException::unauthorized(); }
        };
        $k = Harness::kernel([['GET', '/api/admin', $this->ok(), ['auth' => 'admin']], ['GET', '/me', $this->ok()]], null, $resolver);
        $this->assertSame(401, $k->handle(Harness::req('GET', '/api/admin'))->status);
        $resolver->p = new Principal('u1', 'student', 's1');
        $this->assertSame(403, $k->handle(Harness::req('GET', '/api/admin'))->status, 'a student must not reach admin routes');
        $this->assertSame(200, $k->handle(Harness::req('GET', '/me'))->status);
        $resolver->p = new Principal('u2', 'admin', 's2');
        $this->assertSame(200, $k->handle(Harness::req('GET', '/api/admin'))->status);
        $this->assertSame('{"error":{"code":"FORBIDDEN","message":"This area is for administrators."}}', (function () use ($k, $resolver) { $resolver->p = new Principal('u1', 'student', 's'); return $k->handle(Harness::req('GET', '/api/admin'))->body; })());
    }

    public function testJsonErrorShapeForApiPathsAndHtmlForPages(): void
    {
        $k = Harness::kernel();
        $api = $k->handle(Harness::req('GET', '/api/missing'));
        $this->assertSame(404, $api->status);
        $this->assertSame('NOT_FOUND', $api->decoded()['error']['code']);
        $this->assertContains('application/json', $api->headers['Content-Type']);
        $page = $k->handle(Harness::req('GET', '/missing-page'));
        $this->assertSame(404, $page->status);
        $this->assertContains('text/html', $page->headers['Content-Type']);
        $this->assertContains('<h1>404</h1>', $page->body);
    }

    public function testUnexpectedExceptionsBecomeAGenericFiveHundredWithoutLeaks(): void
    {
        $k = Harness::kernel([['GET', '/api/boom', static function (): Response { throw new RuntimeException('SELECT secret FROM /var/www/hidden.php password=hunter2'); }, ['auth' => 'none']],
                              ['GET', '/boom', static function (): Response { throw new RuntimeException('internal path /home/user/secret'); }, ['auth' => 'none']]]);
        foreach (['/api/boom', '/boom'] as $p) {
            $r = $k->handle(Harness::req('GET', $p));
            $this->assertSame(500, $r->status);
            foreach (['hunter2', '/var/www', '/home/user', 'SELECT', 'RuntimeException'] as $leak) { $this->assertNotContains($leak, $r->body, "$p must not leak"); }
        }
        $this->assertContains('requestId', $k->handle(Harness::req('GET', '/api/boom'))->body, 'an id lets the owner find the log entry');
    }

    public function testHandlersMustReturnAResponse(): void
    {
        $k = Harness::kernel([['GET', '/bad', static fn() => 'a string', ['auth' => 'none']]]);
        $this->assertSame(500, $k->handle(Harness::req('GET', '/bad'))->status);
    }

    public function testSecurityHeadersOnEveryResponseIncludingErrors(): void
    {
        $k = Harness::kernel([['GET', '/ok', $this->ok(), ['auth' => 'none']]]);
        foreach (['/ok', '/missing', '/api/missing'] as $p) {
            $h = $k->handle(Harness::req('GET', $p))->headers;
            foreach (['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'same-origin', 'Cache-Control' => 'no-store'] as $name => $val) { $this->assertSame($val, $h[$name] ?? null, "$p $name"); }
            $this->assertContains("frame-ancestors 'none'", $h['Content-Security-Policy']);
            $this->assertNotContains("unsafe-inline", $h['Content-Security-Policy']);
        }
    }

    public function testHstsOnlyInProduction(): void
    {
        $prod = Env::config(['env' => 'production', 'app_url' => 'https://aryahub.test', 'app_secret' => str_repeat('k', 40), 'db' => ['host' => 'h', 'name' => 'app_test', 'user' => 'u', 'pass' => 'p'] ]);
        $this->assertContains('max-age=', Harness::kernel([], $prod)->handle(Harness::req('GET', '/x'))->headers['Strict-Transport-Security'] ?? '');
        $this->assertFalse(isset(Harness::kernel()->handle(Harness::req('GET', '/x'))->headers['Strict-Transport-Security']), 'no HSTS outside production');
    }

    public function testCrossOriginUnsafeRequestsAreRejected(): void
    {
        $k = Harness::kernel([['POST', '/do', $this->ok(), ['auth' => 'none']], ['GET', '/read', $this->ok(), ['auth' => 'none']]]);
        $this->assertSame(403, $k->handle(Harness::req('POST', '/do', ['origin' => 'https://evil.example']))->status);
        $this->assertSame(403, $k->handle(Harness::req('POST', '/do', ['sec-fetch-site' => 'cross-site']))->status);
        $this->assertSame(200, $k->handle(Harness::req('POST', '/do', ['origin' => 'https://aryahub.test']))->status);
        $this->assertSame(200, $k->handle(Harness::req('POST', '/do'))->status, 'non-browser clients send no Origin');
        $this->assertSame(200, $k->handle(Harness::req('GET', '/read', ['origin' => 'https://evil.example']))->status, 'safe methods are not blocked');
    }

    public function testCsrfTokenRouteOption(): void
    {
        $cfg = Env::config();
        $csrf = new AryaHub\Security\Csrf($cfg->secret());
        $k = Harness::kernel([['POST', '/form', $this->ok(), ['auth' => 'none', 'csrf' => true]]]);
        $this->assertSame('CSRF_INVALID', $k->handle(Harness::req('POST', '/form'))->decoded() === null ? 'CSRF_INVALID' : 'x', 'html route answers with a page');
        $this->assertSame(403, $k->handle(Harness::req('POST', '/form'))->status);
        $this->assertSame(403, $k->handle(Harness::req('POST', '/form', ['x-csrf-token' => 'forged.token']))->status);
        $this->assertSame(200, $k->handle(Harness::req('POST', '/form', ['x-csrf-token' => $csrf->issue()]))->status);
        $this->assertSame(200, $k->handle(Harness::req('POST', '/form', ['content-type' => 'application/x-www-form-urlencoded'], '_csrf=' . urlencode($csrf->issue())))->status, 'form field works for HTML forms');
    }

    public function testRateLimitingReturns429WithRetryAfter(): void
    {
        $k = Harness::kernel([['POST', '/limited', $this->ok(), ['auth' => 'none', 'rateLimit' => [3, 60]]]]);
        for ($i = 0; $i < 3; $i++) { $this->assertSame(200, $k->handle(Harness::req('POST', '/limited'))->status); }
        $r = $k->handle(Harness::req('POST', '/limited'));
        $this->assertSame(429, $r->status);
        $this->assertSame('RATE_LIMITED', $r->decoded()['error']['code'] ?? 'RATE_LIMITED');
        $this->assertTrue((int) ($r->headers['Retry-After'] ?? 0) >= 1);
        $this->assertSame(200, $k->handle(Harness::req('POST', '/limited', [], '', [], '198.51.100.9'))->status, 'another client has its own budget');
    }

    public function testRateLimitStoresNoRawIpAddress(): void
    {
        $k = Harness::kernel([['POST', '/limited', $this->ok(), ['auth' => 'none', 'rateLimit' => [5, 60]]]]);
        $k->handle(Harness::req('POST', '/limited', [], '', [], '192.0.2.123'));
        $this->assertSame(0, (int) Env::db()->value("SELECT COUNT(*) FROM rate_limits WHERE bucket LIKE '%192.0.2.123%'"));
        $this->assertSame(64, strlen((string) Env::db()->value('SELECT bucket FROM rate_limits LIMIT 1')), 'bucket is an HMAC');
    }

    public function testAppPublicRouteAllowlistIsPinned(): void
    {
        $app = AryaHub\App::build(Env::config(), Env::db());
        $public = [];
        foreach ($app['kernel']->router()->describe() as $r) { if ($r['auth'] === 'none') { $public[] = $r['method'] . ' ' . $r['pattern']; } }
        sort($public);
        $expected = AryaHub\App::PUBLIC_ROUTES; sort($expected);
        $this->assertSame($expected, $public, 'a new public route must be added to App::PUBLIC_ROUTES deliberately');
    }

    public function testRealAppServesHomeHealthAndDeniesUnknownProtectedPaths(): void
    {
        $app = AryaHub\App::build(Env::config(), Env::db());
        $k = $app['kernel'];
        $home = $k->handle(Harness::req('GET', '/'));
        $this->assertSame(200, $home->status);
        $this->assertContains('AryaHub Learning', $home->body);
        $this->assertSame('ok', $k->handle(Harness::req('GET', '/api/health'))->decoded()['status']);
        $this->assertSame(401, $k->handle(Harness::req('GET', '/api/auth/me'))->status, 'real auth routes exist and deny anonymous callers');
    }
}
