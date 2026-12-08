<?php
declare(strict_types=1);

/** The self-hosted fonts: every url() in fonts.css is a real local file, and the licences ship with them. */
final class FontFilesTest extends TestCase
{
    public function testEveryFontTheStylesheetNamesIsALocalFileWithItsLicence(): void
    {
        $assets = dirname(__DIR__) . '/public/assets/';
        $css = (string) file_get_contents($assets . 'css/fonts.css');
        preg_match_all('#url\("([^"]+)"\)#', $css, $m);
        $clock = array_map(static fn (string $f): string => "../fonts/clock/$f.ttf", ['mono', 'round', 'narrow', 'bold', 'segment']);
        $this->assertSame(array_merge(['../fonts/Vazirmatn-Variable.woff2'], $clock), $m[1], 'exactly these local files, no CDN');
        $this->assertContains('font-display: swap', $css);
        $this->assertSame('wOF2', (string) file_get_contents($assets . 'css/' . $m[1][0], false, null, 0, 4), 'a woff2 file');
        foreach ($clock as $file) { $this->assertSame("\x00\x01\x00\x00", (string) file_get_contents($assets . 'css/' . $file, false, null, 0, 4), "$file is a TrueType file"); }
        $this->assertContains('SIL Open Font License', (string) file_get_contents($assets . 'fonts/OFL.txt'));
        $this->assertContains('Bitstream Vera Fonts Copyright', (string) file_get_contents($assets . 'fonts/clock/LICENSE-DejaVu.txt'));
        $this->assertContains('CC0 1.0', (string) file_get_contents($assets . 'fonts/clock/README.txt'));
    }
}
