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

    /** The API side (anonymous 401, student 403 for every dataset) is pinned by ExportTest; this pins the page and where it is linked from. */
    public function testTheExportPageIsAdminOnlyAndLinkedOnlyFromTheAdminPanel(): void
    {
        $main = $this->src('main.js');
        preg_match_all("/\{ path: '(\/admin[^']*)', access: '(\w+)'/", $main, $m, PREG_SET_ORDER);
        $this->assertSame(12, count($m), 'twelve admin routes (0.7.0 adds site status)');
        foreach ($m as [, $path, $access]) { $this->assertSame('admin', $access, "$path is an admin route"); }
        $this->assertContains("{ path: '/admin/export', access: 'admin', load: () => import('./pages/admin/export.js') }", $main);
        // Signed out: to the login page. Signed in but not an admin: the forbidden page, and the page module is never loaded.
        $this->assertContains("if (found?.route.access === 'admin' && status !== 'authenticated') { router.go('/login', { next: path }); return; }", $main);
        $this->assertContains("if (found?.route.access === 'admin' && status === 'authenticated' && !isAdmin()) { replaceChildrenOf(main, (await import('./pages/errors.js')).forbidden()); return; }", $main);
        // A student who types #/admin goes to their own home; every other admin page still shows the forbidden page.
        $this->assertContains("if (path === '/admin' && status === 'authenticated' && !isAdmin()) { router.go('/'); return; }", $main);
        $this->assertTrue(strpos($main, "path === '/admin' && status") < strpos($main, "replaceChildrenOf(main, (await import('./pages/errors.js')).forbidden())"), 'the redirect precedes the forbidden page');
        $this->assertSame(1, preg_match('/\bconst page = found \? await found\.route\.load\(\)/', $main), 'the page is loaded only after the access checks');
        $this->assertTrue(strpos($main, '!isAdmin()') < strpos($main, 'await found.route.load()'), 'the role check comes before the page loads');
        $this->assertContains("export const isAdmin = () => auth.get().user?.role === 'admin';", $this->src('core/auth.js'));

        // The only link to the export page is the admin tab bar; the site menu shows just the (hidden by default) admin link.
        $root = dirname(__DIR__) . '/public/assets/js/';
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        $linkers = [];
        foreach ($it as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root)));
            if (str_ends_with($rel, '.js') && preg_match('#["\']\#?/admin/export["\']#', (string) file_get_contents($f->getPathname()))) { $linkers[] = $rel; }
        }
        $outside = array_values(array_filter($linkers, static fn(string $f): bool => !str_starts_with($f, 'pages/admin/')));
        $this->assertSame(['main.js'], $outside, 'outside the admin pages only the router names the export page: ' . implode(', ', $linkers));
        $this->assertContains('["/admin/export","خروجی داده"]', $this->src('pages/admin/common.js'));
        $shell = $this->src('ui/shell.js');
        $this->assertSame(0, preg_match('#/admin/#', $shell), 'the site menu links no admin sub-page');
    }

    public function testNavigationLabelsAreUnique(): void
    {
        $nav = $this->faNav();
        $this->assertSame(count($nav), count(array_unique($nav)), 'fa.nav labels are unique: ' . implode('، ', $nav));
        $this->assertSame('امتحان‌ها', $nav['exams']);
        $this->assertSame('آزمون‌ها', $nav['quizzes']);

        $menu = $this->siteMenuLabels();
        $this->assertSame(11, count($menu), 'eleven menu items, the admin link included (0.9.0 adds the study room)');
        $this->assertSame('اتاق مطالعه', $menu[1], 'the study room sits right after home, inside the phone bar');
        $this->assertSame($menu, array_values(array_unique($menu)), 'site menu labels are unique: ' . implode('، ', $menu));

        $this->assertSame(1, preg_match('/export const adminNav=.*?\[(\[".*?"\])\]\.map/u', $this->src('pages/admin/common.js'), $m), 'the admin tab list is found');
        preg_match_all('/\["[^"]+","([^"]+)"\]/u', $m[1], $tabs);
        $this->assertSame(12, count($tabs[1]), 'twelve admin tabs (0.7.0 adds site status)');
        $this->assertSame($tabs[1], array_values(array_unique($tabs[1])), 'admin tab labels are unique');
        $this->assertContains("['exams','امتحان‌ها']", $this->src('pages/admin/content.js'));
    }

    /** 0.4.2 and earlier: the task, note and goal forms had no submit button, so nothing could be saved. */
    public function testTheWorkspaceFormsCanBeSubmittedAndShowRefusals(): void
    {
        $common = $this->src('pages/student/workspace-common.js');
        $this->assertContains("h('button', { type: 'submit', class: 'btn' }, fa.workspace.save)", $common);
        $this->assertContains("onSubmit: guard(() => onSubmit(new FormData(form), form)) },", $common);
        $this->assertContains("role: 'alert'", $common);
        foreach (['tasks', 'notes', 'goals'] as $page) {
            $src = $this->src("pages/student/workspace-$page.js");
            $this->assertContains('return formSheet(', $src, "$page uses the shared form");
            $this->assertNotContains('.slice(0, 16)', $src, "$page does not put a UTC time into a local input");
        }
        $this->assertNotContains("name: 'subjectId', maxlength: 36", $this->src('pages/student/workspace-notes.js'), 'the subject is chosen, not typed as an id');
    }
}
