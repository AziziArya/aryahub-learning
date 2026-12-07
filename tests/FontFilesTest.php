<?php
declare(strict_types=1);

/** The self-hosted Vazirmatn font: every url() in fonts.css is a real local woff2, and its licence ships with it. */
final class FontFilesTest extends TestCase
{
    public function testEveryFontTheStylesheetNamesIsALocalWoff2WithItsLicence(): void
    {
        $assets = dirname(__DIR__) . '/public/assets/';
        $css = (string) file_get_contents($assets . 'css/fonts.css');
        preg_match_all('#url\("([^"]+)"\)#', $css, $m);
        $this->assertSame(['../fonts/Vazirmatn-Variable.woff2'], $m[1], 'one local file, no CDN');
        $this->assertContains('font-display: swap', $css);
        $this->assertSame('wOF2', (string) file_get_contents($assets . 'css/' . $m[1][0], false, null, 0, 4), 'a woff2 file');
        $this->assertContains('SIL Open Font License', (string) file_get_contents($assets . 'fonts/OFL.txt'));
    }
}
