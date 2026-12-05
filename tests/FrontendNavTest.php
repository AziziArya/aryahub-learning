<?php
declare(strict_types=1);

/** Static checks on the navigation sources (CI runs PHP only, there is no JS test runner). */
final class FrontendNavTest extends TestCase
{
    private function src(string $rel): string { return (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/' . $rel); }

    /** @return array<string, string> fa.nav key => label */
    private function faNav(): array
    {
        $this->assertSame(1, preg_match('/^\s*nav:\s*\{([^}]*)\}/m', $this->src('core/fa.js'), $m), 'fa.nav is one flat object');
        preg_match_all("/(\w+):\s*'([^']*)'/u", $m[1], $pairs, PREG_SET_ORDER);
        $nav = [];
        foreach ($pairs as [, $key, $label]) { $nav[$key] = $label; }
        return $nav;
    }

    /** @return list<string> the labels of the main site menu, in order */
    private function siteMenuLabels(): array
    {
        $shell = $this->src('ui/shell.js');
        $this->assertSame(1, preg_match("/class: 'site-nav__links'[^\n]*\n(.*?)\n\s*\),\s*\n\s*userMenu/s", $shell, $m), 'the site menu block is found');
        $nav = $this->faNav();
        $labels = [];
        foreach (explode("\n", $m[1]) as $line) {
            $line = trim($line);
            if ($line === 'adminLink,') { $this->assertSame(1, preg_match("/const adminLink = h\('a', \{[^}]*\}, fa\.nav\.(\w+)\)/", $shell, $a)); $labels[] = $nav[$a[1]] ?? '?'; continue; }
            $this->assertSame(1, preg_match("/^h\('a', \{ href: '#[^']*', 'data-nav': '[^']*' \}, (?:fa\.nav\.(\w+)|'([^']+)')\),$/u", $line, $l), "menu line: $line");
            $labels[] = ($l[1] ?? '') !== '' ? ($nav[$l[1]] ?? '?') : $l[2];
        }
        return $labels;
    }

    public function testTheAdminLinkFollowsTheSignedInRole(): void
    {
        $shell = $this->src('ui/shell.js');
        // The shell is mounted before loadMe() resolves, so a role check while building the menu is always false.
        $this->assertSame(0, preg_match('/role === .admin. \? h\(/', $shell), 'the admin link is not decided once at mount time');
        $this->assertSame(1, preg_match("/const adminLink = h\('a', \{ href: '#\/admin', 'data-nav': '\/admin', hidden: true \}/", $shell), 'the admin link starts hidden');
        $this->assertSame(1, preg_match("/const renderUser = \(state\) => \{\s*adminLink\.hidden = !\(state\.status === 'authenticated' && state\.user\?\.role === 'admin'\);/", $shell),
            'renderUser shows it only to a signed-in admin');
        $this->assertContains('auth.subscribe(renderUser);', $shell);
        $this->assertContains('renderUser(auth.get());', $shell);
        $this->assertContains('[hidden] { display: none !important; }', (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/base.css'),
            'hidden beats the display rule of the nav links');
    }

    public function testNavigationLabelsAreUnique(): void
    {
        $nav = $this->faNav();
        $this->assertSame(count($nav), count(array_unique($nav)), 'fa.nav labels are unique: ' . implode('، ', $nav));
        $this->assertSame('امتحان‌ها', $nav['exams']);
        $this->assertSame('آزمون‌ها', $nav['quizzes']);

        $menu = $this->siteMenuLabels();
        $this->assertSame(9, count($menu), 'nine menu items, the admin link included');
        $this->assertSame($menu, array_values(array_unique($menu)), 'site menu labels are unique: ' . implode('، ', $menu));

        $this->assertSame(1, preg_match('/export const adminNav=.*?\[(\[".*?"\])\]\.map/u', $this->src('pages/admin/common.js'), $m), 'the admin tab list is found');
        preg_match_all('/\["[^"]+","([^"]+)"\]/u', $m[1], $tabs);
        $this->assertSame(10, count($tabs[1]), 'ten admin tabs');
        $this->assertSame($tabs[1], array_values(array_unique($tabs[1])), 'admin tab labels are unique');
        $this->assertContains("['exams','امتحان‌ها']", $this->src('pages/admin/content.js'));
    }
}
