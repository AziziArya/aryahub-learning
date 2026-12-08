<?php
declare(strict_types=1);

/**
 * The browser's own append/prepend/replaceChildren turn null and undefined into the words "null" and "undefined"
 * (0.9.0: a "null" stood between two panels of the study room and one in the user menu). core/dom.js append() and
 * replaceChildrenOf() skip them, so a native call must never be handed a value that can be empty.
 */
final class FrontendNullTextTest extends TestCase
{
    public function testNoNativeDomCallCanReceiveNull(): void
    {
        $root = dirname(__DIR__) . '/public/assets/js/';
        $found = [];
        $files = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!str_ends_with($f->getFilename(), '.js')) { continue; }
            $files++;
            foreach (self::risky((string) file_get_contents($f->getPathname())) as $line) { $found[] = str_replace('\\', '/', substr($f->getPathname(), strlen($root))) . ":$line"; }
        }
        $this->assertTrue($files > 50, 'the modules are found');
        $this->assertSame([], $found, 'use append() or replaceChildrenOf() from core/dom.js here');
    }

    public function testTheCheckSeesTheTwoBugsItWasWrittenFor(): void
    {
        $this->assertSame([1], self::risky("room.append(title, garden?.el ?? null, look);"));
        $this->assertSame([2], self::risky("x();\nmenu.append(a,\n  installable ? h('button', {}, 'x') : null,\n  b);"));
        $this->assertSame([], self::risky("append(room, [garden?.el ?? null]); list.replaceChildren(...items.map((i) => i ?? null)); el.append(h('p', {}, a?.b));"));
    }

    /** @return list<int> lines of native calls whose own arguments (not those of calls nested in them) can be empty */
    private static function risky(string $src): array
    {
        $lines = [];
        preg_match_all('/\.(append|prepend|replaceChildren|replaceWith)\(/', $src, $calls, PREG_OFFSET_CAPTURE);
        foreach ($calls[0] as [$match, $offset]) {
            $depth = 1;
            $own = '';
            for ($i = $offset + strlen($match), $n = strlen($src); $depth > 0 && $i < $n; $i++) {
                $c = $src[$i];
                if (str_contains('([{', $c)) { $depth++; } elseif (str_contains(')]}', $c)) { $depth--; } elseif ($depth === 1) { $own .= $c; }
            }
            if (preg_match('/\bnull\b|\bundefined\b|\?\.|&&/', $own)) { $lines[] = substr_count($src, "\n", 0, $offset) + 1; }
        }
        return $lines;
    }
}
