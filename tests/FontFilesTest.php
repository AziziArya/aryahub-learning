<?php
declare(strict_types=1);

/** The Vazirmatn files are optional (the owner adds them). When they are in the repository they must be a real woff2 with its licence. */
final class FontFilesTest extends TestCase
{
    public function testTheFontIsEitherAbsentOrAWoff2WithItsLicence(): void
    {
        $assets = dirname(__DIR__) . '/public/assets/';
        $this->assertContains('url("../fonts/Vazirmatn-Variable.woff2")', (string) file_get_contents($assets . 'css/fonts.css'));
        $font = $assets . 'fonts/Vazirmatn-Variable.woff2';
        if (!is_file($font)) { return; }
        $this->assertSame('wOF2', (string) file_get_contents($font, false, null, 0, 4), 'a woff2 file');
        $this->assertTrue(is_file($assets . 'fonts/OFL.txt'), 'the licence text ships with the font');
    }
}
