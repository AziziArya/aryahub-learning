<?php
declare(strict_types=1);

/**
 * Static check of the Persian text table (CI runs PHP only, there is no JS test runner). Every `fa.<group>.<key>` that a page, a
 * component or the router reads must exist in core/fa.js. A missing group makes the page module throw while it loads
 * (`export const title = fa.quiz.title` with no fa.quiz: five quiz pages were blank in 0.3.5); a missing key shows as "undefined".
 * Dynamic lookups such as fa.errors[code] stop at the group, which must exist.
 */
final class FrontendTextKeysTest extends TestCase
{
    private function root(): string { return dirname(__DIR__) . '/public/assets/js/'; }

    /** @return array<string, mixed> the `fa` object of core/fa.js: nested arrays, strings at the leaves */
    private function faTable(): array
    {
        $src = (string) file_get_contents($this->root() . 'core/fa.js');
        $this->assertSame(1, preg_match('/export const fa = /', $src, $m, PREG_OFFSET_CAPTURE), 'core/fa.js exports fa');
        $i = $m[0][1] + strlen($m[0][0]);
        $v = $this->value($src, $i);
        $this->assertTrue(is_array($v), 'fa is an object');
        return $v;
    }

    /** Minimal reader for the object literal of fa.js: nested objects, 'single' or "double" quoted strings, numbers, // and block comments. */
    private function value(string $s, int &$i): mixed
    {
        $skip = function () use ($s, &$i): void {
            while ($i < strlen($s)) {
                if (in_array($s[$i], [' ', "\t", "\r", "\n"], true)) { $i++; }
                elseif (substr($s, $i, 2) === '//') { $nl = strpos($s, "\n", $i); $i = $nl === false ? strlen($s) : $nl + 1; }
                elseif (substr($s, $i, 2) === '/*') { $e = strpos($s, '*/', $i); $i = $e === false ? strlen($s) : $e + 2; }
                else { break; }
            }
        };
        $string = function () use ($s, &$i): string {
            $q = $s[$i++];
            $out = '';
            while ($i < strlen($s) && $s[$i] !== $q) {
                if ($s[$i] === '\\') { $i++; $out .= $s[$i] ?? ''; $i++; continue; }
                if ($s[$i] === "\n") { $this->fail('a string runs over the end of the line near offset ' . $i); }
                $out .= $s[$i++];
            }
            $i++;
            return $out;
        };
        $skip();
        $c = $s[$i] ?? '';
        if ($c === '{') {
            $i++;
            $obj = [];
            while (true) {
                $skip();
                while (($s[$i] ?? '') === ',') { $i++; $skip(); }
                if (($s[$i] ?? '') === '}') { $i++; return $obj; }
                if ($i >= strlen($s)) { $this->fail('core/fa.js ends inside an object'); }
                if ($s[$i] === "'" || $s[$i] === '"') { $key = $string(); }
                elseif (preg_match('/\G[A-Za-z_$][\w$]*/', $s, $km, 0, $i) === 1) { $key = $km[0]; $i += strlen($key); }
                else { $this->fail('unexpected text in core/fa.js near offset ' . $i . ': ' . substr($s, $i, 30)); }
                $skip();
                if (($s[$i] ?? '') !== ':') { $this->fail("core/fa.js: expected ':' after key $key"); }
                $i++;
                $obj[$key] = $this->value($s, $i);
            }
        }
        if ($c === "'" || $c === '"') { return $string(); }
        if (preg_match('/\G-?\d+(\.\d+)?/', $s, $nm, 0, $i) === 1) { $i += strlen($nm[0]); return $nm[0]; }
        $this->fail('core/fa.js holds something other than text and objects near offset ' . $i . ': ' . substr($s, $i, 30));
    }

    /** @return array<string, list<string>> "group.key.…" => files that read it */
    private function references(): array
    {
        $refs = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root(), FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($this->root())));
            if (!str_ends_with($rel, '.js') || $rel === 'core/fa.js') { continue; }
            // Not after a letter, "." , "/" or a quote: that would be `foo.fa.x`, the import path '../core/fa.js' or text.
            preg_match_all('/(?<![\w$.\/\'"])fa((?:\.[A-Za-z_$][\w$]*)+)/', (string) file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $path) { $refs[substr($path, 1)][] = $rel; }
        }
        ksort($refs);
        return array_map(static fn(array $files): array => array_values(array_unique($files)), $refs);
    }

    public function testEveryTextKeyThePagesReadExistsInFaJs(): void
    {
        $fa = $this->faTable();
        $refs = $this->references();
        $this->assertTrue(count($refs) >= 150, 'the scan finds the references (found ' . count($refs) . ')');
        $missing = [];
        foreach ($refs as $path => $files) {
            $node = $fa;
            foreach (explode('.', $path) as $key) {
                if (!is_array($node)) { break; }   // a text leaf: what follows is a property of the string
                if (!array_key_exists($key, $node)) { $missing[] = "fa.$path (" . implode(', ', $files) . ')'; break; }
                $node = $node[$key];
            }
        }
        $this->assertSame([], $missing, "text keys that pages read but core/fa.js does not define:\n" . implode("\n", $missing));
    }

    public function testTheQuizAndWorkspaceTextsLiveWhereThePagesLookForThem(): void
    {
        $fa = $this->faTable();
        $this->assertTrue(isset($fa['quiz']['title'], $fa['quiz']['listTitle'], $fa['quiz']['historyTitle'], $fa['quiz']['result']), 'fa.quiz is a top-level group');
        $this->assertFalse(isset($fa['academic']['quiz']), 'the quiz texts are not nested under fa.academic any more (nothing reads them there)');
        $this->assertTrue(is_array($fa['workspace']['events'] ?? null), 'the progress page indexes fa.workspace.events');
        foreach (['quiz_submitted', 'assignment_completed', 'task_completed', 'focus_completed', 'note_created', 'community_quiz_created', 'challenge_completed', 'badge_awarded'] as $e) {
            $this->assertTrue(is_string($fa['workspace']['events'][$e] ?? null), "a label for $e");
        }
        $this->assertSame(1, preg_match('/private const RECENT = \[([^\]]*)\]/', (string) file_get_contents(dirname(__DIR__) . '/app/src/Modules/Workspace/ProgressService.php'), $m));
        preg_match_all("/'(\w+)'/", $m[1], $names);
        $this->assertSame($names[1], array_keys($fa['workspace']['events']), 'one label per recent-activity event of the server, in its order');
    }

    /** The admin users page shows messageFor(error): every code the user-management API can answer with needs a Persian text. */
    public function testEveryErrorCodeOfTheUserManagementApiHasAPersianText(): void
    {
        $fa = $this->faTable();
        $codes = ['NOT_FOUND', 'FORBIDDEN', 'RATE_LIMITED', 'VALIDATION_ERROR'];
        foreach (['Admin/UserDeletion.php', 'Admin/AdminController.php'] as $file) {
            $src = (string) file_get_contents(dirname(__DIR__) . '/app/src/Modules/' . $file);
            preg_match_all("/'((?:CANNOT|USER|EMAIL|FULL)_[A-Z_]+)'/", $src, $m);
            array_push($codes, ...$m[1]);
        }
        $codes = array_values(array_unique($codes));
        $this->assertTrue(count($codes) >= 8, 'the codes were found in the PHP sources: ' . implode(', ', $codes));
        foreach ($codes as $code) {
            $this->assertTrue(is_string($fa['errors'][$code] ?? null) && $fa['errors'][$code] !== '', "fa.errors.$code has a Persian text");
        }
    }

    public function testEveryBadgeAndCategoryHasAPersianText(): void
    {
        $fa = $this->faTable();
        $src = (string) file_get_contents(dirname(__DIR__) . '/app/src/Modules/Gamification/BadgeService.php');
        preg_match_all("/^\s+\['([a-z0-9_]+)', '[^']*', '[^']*', '([a-z]+)', \[/m", $src, $m, PREG_SET_ORDER);
        $this->assertTrue(count($m) >= 11, 'the badge catalogue was found: ' . count($m));
        foreach ($m as [, $code, $category]) {
            $this->assertTrue(is_string($fa['badges']['catalog'][$code]['name'] ?? null) && is_string($fa['badges']['catalog'][$code]['description'] ?? null), "fa.badges.catalog.$code has a name and a description");
            $this->assertTrue(is_string($fa['badges']['categories'][$category] ?? null), "fa.badges.categories.$category");
        }
    }
}
