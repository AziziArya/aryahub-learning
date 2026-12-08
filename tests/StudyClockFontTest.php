<?php

declare(strict_types=1);

/** The study clock: Latin digits, a choice of self-hosted fonts, and the choice kept with the other settings. */
final class StudyClockFontTest extends TestCase
{
    private function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $path);
    }

    public function testEveryChoiceHasALocalFontFileAWidthAndAName(): void
    {
        $fonts = \AryaHub\Modules\Study\StudyService::SETTINGS['font'];
        $this->assertSame(['mono', 'round', 'narrow', 'bold', 'digital'], $fonts);
        $css = $this->read('public/assets/css/study.css');
        $faces = $this->read('public/assets/css/fonts.css');
        preg_match('/\bfonts: \{([^}]*)\}/', $this->read('public/assets/js/core/fa.js'), $names);
        foreach ($fonts as $font) {
            $this->assertTrue((bool) preg_match('/\.study\[data-font="' . $font . '"\] \.clock \{ --clock-font: "([^"]+)"; --clock-em: /', $css, $m), "$font has a rule");
            $this->assertTrue((bool) preg_match('/font-family: "' . $m[1] . '"; src: url\("\.\.\/fonts\/clock\/(\w+\.ttf)"\)/', $faces, $f), "$font is declared");
            $file = dirname(__DIR__) . '/public/assets/fonts/clock/' . $f[1];
            $this->assertSame("\x00\x01\x00\x00", (string) file_get_contents($file, false, null, 0, 4));
            $this->assertContains("$font: '", $names[1] ?? '');
        }
        $this->assertNotContains('//', preg_replace('/\/\*.*?\*\//s', '', $faces));
        $this->assertTrue(is_file(dirname(__DIR__) . '/public/assets/fonts/clock/LICENSE-DejaVu.txt'));
        $this->assertContains("choose('font', T.fonts)", $this->read('public/assets/js/pages/student/study.js'));
    }

    public function testClockDigitsAreLatin(): void
    {
        $clocks = $this->read('public/assets/js/ui/study/clocks.js');
        $this->assertNotContains('faNumber', $clocks);
        $this->assertContains("String(n).padStart(2, '0')", $clocks);
    }
}
