<?php
declare(strict_types=1);

use AryaHub\Version;

/** The web app files (manifest, icons, service worker, offline page). Behaviour in a real browser is not covered here. */
final class PwaTest extends TestCase
{
    private function file(string $rel): string { return (string) file_get_contents(dirname(__DIR__) . '/public/' . $rel); }

    public function testTheManifestStaysInsideTheInstallFolderAndItsIconsExist(): void
    {
        $m = json_decode($this->file('assets/manifest.webmanifest'), true);
        $this->assertSame(['آریاهاب', 'fa', 'rtl', '../', '../', 'standalone'], [$m['name'], $m['lang'], $m['dir'], $m['start_url'], $m['scope'], $m['display']]);
        $sizes = [];
        foreach ($m['icons'] as $icon) {
            $path = dirname(__DIR__) . '/public/assets/' . $icon['src'];
            $this->assertTrue(is_file($path), $icon['src'] . ' is missing');
            $info = getimagesize($path);
            $this->assertSame($icon['sizes'], $info[0] . 'x' . $info[1]);
            $sizes[] = $icon['purpose'] . ':' . $icon['sizes'];
        }
        $this->assertSame(['any:192x192', 'any:512x512', 'maskable:512x512'], $sizes);
    }

    public function testTheServiceWorkerFollowsTheApplicationVersion(): void
    {
        $this->assertContains("const RELEASE = '" . Version::APP . "';", $this->file('sw.js'), 'bump sw.js together with Version::APP');
        preg_match_all('/\?v=([0-9.]+)/', $this->file('offline.html'), $m);
        $this->assertSame([Version::APP], array_values(array_unique($m[1])), 'bump offline.html together with Version::APP');
    }

    public function testEveryPrecachedFileExists(): void
    {
        preg_match('/const PRECACHE = \[(.*?)\];/s', $this->file('sw.js'), $block);
        preg_match_all('/[\'`]([^\'`?]+)(?:\?v=\$\{RELEASE\})?[\'`]/', $block[1], $m);
        $this->assertTrue(count($m[1]) >= 7);
        foreach ($m[1] as $rel) { $this->assertTrue(is_file(dirname(__DIR__) . '/public/' . $rel), $rel . ' is precached but missing'); }
    }

    public function testApiAnswersAndSessionPagesAreNeverCached(): void
    {
        $sw = $this->file('sw.js');
        $this->assertContains("if (path === 'api' || path.startsWith('api/')) { return; }", $sw);
        $this->assertContains("if (request.method !== 'GET') { return; }", $sw);
        // A page is only ever fetched from the network; the one stored HTML file is the offline notice.
        $this->assertContains("event.respondWith(fetch(request).catch(async () => (await caches.match('offline.html')) ?? Response.error()));", $sw);
        $this->assertContains("includes('text/html')", $sw);
        preg_match_all("/'([a-z-]+\.html)'/", $sw, $html);
        $this->assertSame(['offline.html'], array_values(array_unique($html[1])), 'the offline notice is the only stored page');
    }

    public function testTheOfflinePageObeysTheContentSecurityPolicy(): void
    {
        $page = $this->file('offline.html');
        $this->assertNotContains('<script', $page);
        $this->assertNotContains('style=', $page);
        $this->assertNotContains('<style', $page);
        $this->assertContains('طراحی و ساخت: آریا عزیزی', $page);
    }

    public function testTheShellLinksTheManifestUnderTheBasePath(): void
    {
        $shell = (string) file_get_contents(dirname(__DIR__) . '/templates/shell.php');
        $this->assertContains("<?= \$e(\$v['base'] ?? '') ?>/assets/manifest.webmanifest", $shell);
        $this->assertContains('viewport-fit=cover', $shell);
        $this->assertContains('AddType application/manifest+json .webmanifest', $this->file('.htaccess'));
    }
}
