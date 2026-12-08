<?php
declare(strict_types=1);

/** Static guard for the clock on narrow screens. The widths themselves were measured in a browser, not here. */
final class StudyClockFitTest extends TestCase
{
    public function testEveryTextFaceIsCappedByTheWidthItSitsIn(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/study.css');
        $rules = 0;
        foreach (preg_split('/\R/', $css) ?: [] as $line) {
            if (!preg_match('/\.(clock__digital|clock__minimal|flip__card|ring-clock__text) \{.*?font-size:\s*([^;]+);/', $line, $m)) { continue; }
            $rules++;
            $this->assertTrue(str_contains($m[2], 'cqi'), "$m[1] must be capped relative to its container");
        }
        $this->assertSame(6, $rules, 'four faces, and two of them again inside a scene');
        $this->assertTrue(str_contains($css, '.clock[data-parts="2"]'));
        $this->assertTrue(str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/js/ui/study/clocks.js'), 'el.dataset.parts'));
    }
}
