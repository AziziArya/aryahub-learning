<?php
declare(strict_types=1);

/** Managed browsers can suppress the native pop-ups, which leaves a button that does nothing: questions are asked inside the page. */
final class FrontendDialogTest extends TestCase
{
    public function testNoNativeConfirmPromptOrAlert(): void
    {
        $root = dirname(__DIR__) . '/public/assets/js';
        $seen = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'js') { continue; }
            $seen++;
            $code = preg_replace('#^\s*(//|/\*\*).*$#m', '', (string) file_get_contents($f->getPathname()));
            $this->assertSame(0, preg_match('/(?<![\w.])(?:window\.)?(?:confirm|prompt|alert)\(\s*[\'"`a-zA-Z]/', $code), 'native pop-up in ' . $f->getFilename());
            $this->assertSame(0, preg_match('/window\.(confirm|prompt|alert)\b/', $code), 'native pop-up in ' . $f->getFilename());
        }
        $this->assertTrue($seen > 40);
        $ui = (string) file_get_contents($root . '/ui/feedback.js');
        foreach (["h('dialog', { role: 'dialog'", 'showModal()', 'export const confirmDialog', 'fa.common.cancel'] as $needle) { $this->assertContains($needle, $ui); }
    }
}
