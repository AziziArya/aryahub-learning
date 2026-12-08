<?php
declare(strict_types=1);

use AryaHub\App;

/** The single-page shell served at "/" and "/reset-password": Persian RTL, external assets only, nothing sensitive echoed. */
final class ShellTest extends TestCase
{
    private function kernel(): AryaHub\Http\Kernel { return App::build(Env::config(), Env::db())['kernel']; }

    private function page(string $path): AryaHub\Http\Response { return $this->kernel()->handle(Harness::req('GET', $path)); }

    private function pub(): string { return dirname(__DIR__) . '/public'; }

    public function testRootServesAPersianRightToLeftShell(): void
    {
        $r = $this->page('/');
        $this->assertSame(200, $r->status);
        $this->assertContains('text/html', $r->headers['Content-Type']);
        $this->assertContains('<html lang="fa" dir="rtl">', $r->body);
        $this->assertContains('id="app"', $r->body);
        $this->assertContains('AryaHub Learning', $r->body);
    }

    public function testShellHasNoInlineScriptOrStyleSoTheCspHolds(): void
    {
        $body = $this->page('/')->body;
        $this->assertSame(0, preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $body), 'every script must be an external file');
        $this->assertSame(0, preg_match('/<style\b/i', $body), 'no style blocks');
        $this->assertSame(0, preg_match('/\sstyle=/i', $body), 'no style attributes');
        $this->assertSame(0, preg_match('/\son[a-z]+=/i', $body), 'no inline event handlers');
        $csp = $this->page('/')->headers['Content-Security-Policy'];
        $this->assertNotContains('unsafe-inline', $csp);
    }

    public function testEveryAssetTheShellReferencesExistsOnDisk(): void
    {
        $body = $this->page('/')->body;
        preg_match_all('#(?:href|src)="(/assets/[^"?]+)(?:\?[^"]*)?"#', $body, $m);
        $this->assertTrue(count($m[1]) >= 6, 'expected 5 stylesheets and the module script');
        foreach ($m[1] as $path) { $this->assertTrue(is_file($this->pub() . $path), "missing asset $path"); }
        $this->assertContains('type="module"', $body);
    }

    public function testItSaysWhetherAnInviteCodeIsAskedForWithoutShowingTheCode(): void
    {
        $with = App::build(Env::config(['registration_invite_code' => 'class-secret-91']), Env::db())['kernel']->handle(Harness::req('GET', '/'))->body;
        $this->assertContains('<meta name="invite-required" content="1">', $with);
        $this->assertNotContains('class-secret-91', $with);
        $open = App::build(Env::config(['registration_invite_code' => '']), Env::db())['kernel']->handle(Harness::req('GET', '/'))->body;
        $this->assertNotContains('invite-required', $open);
    }

    public function testResetPasswordIsAPublicPageAndNeverEchoesTheToken(): void
    {
        $token = 'SECRET-TOKEN-abcdefghijklmnopqrstuvwxyz';
        $r = $this->kernel()->handle(new AryaHub\Http\Request('GET', '/reset-password', ['token' => $token], [], [], '', '203.0.113.7'));
        $this->assertSame(200, $r->status);
        $this->assertNotContains($token, $r->body, 'the token stays in the address bar for the script, never in the HTML');
        $this->assertContains('id="app"', $r->body);
    }

    public function testApiPathsKeepAnsweringJsonAndUnknownPagesStay404(): void
    {
        $k = $this->kernel();
        $api = $k->handle(Harness::req('GET', '/api/nothing'));
        $this->assertSame(404, $api->status);
        $this->assertContains('application/json', $api->headers['Content-Type']);
        $this->assertSame(404, $k->handle(Harness::req('GET', '/somewhere-else'))->status, 'only the two declared pages serve the shell');
        $this->assertSame(401, $k->handle(Harness::req('GET', '/api/auth/me'))->status);
    }

    public function testSetupPageIsUntouchedByTheShell(): void
    {
        $k = App::build(Env::config(['setup_token' => str_repeat('t', 30)]), Env::db())['kernel'];
        $r = $k->handle(Harness::req('GET', '/setup'));
        $this->assertSame(200, $r->status);
        $this->assertContains('Pre-flight checks', $r->body);
        $this->assertNotContains('id="app"', $r->body);
    }

    public function testStylesheetsDoNotUsePhysicalLeftRightDirections(): void
    {
        foreach (glob($this->pub() . '/assets/css/*.css') ?: [] as $f) {
            $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($f));
            $this->assertSame(0, preg_match('/(?<![-\w])(margin|padding|border)-(left|right)\b|(?<![-\w])(left|right)\s*:|text-align\s*:\s*(left|right)\b/', $css), basename($f) . ' must use logical properties for RTL');
        }
    }
}
