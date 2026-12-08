<?php

declare(strict_types=1);

/** Static checks of the menu and the home page: where the suggestions link lives and how menu items are drawn. */
final class NavigationUiTest extends TestCase
{
    private function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $path);
    }

    public function testSuggestionsLeftTheMenuForTheBottomOfTheHomePage(): void
    {
        $this->assertNotContains('suggestions', $this->read('public/assets/js/ui/shell.js'));
        $home = $this->read('public/assets/js/pages/student/dashboard.js');
        $this->assertContains("h('a', { class: 'btn btn--quiet', href: '#/suggestions' }, fa.nav.suggestions)", $home);
        $this->assertTrue((bool) preg_match('/\n    contact\(\)\);\n\}\s*$/', str_replace("\r", '', $home)), 'the contact section is the last thing on the home page');
        $this->assertContains("path: '/suggestions'", $this->read('public/assets/js/main.js'));
    }

    public function testEveryItemUnderTheMenuIsAButtonAndLogoutIsARealOne(): void
    {
        $shell = str_replace("", '', $this->read('public/assets/js/ui/shell.js'));
        $this->assertTrue((bool) preg_match('/append\(userMenu, \[(.*?)\]\);
/s', $shell, $m), 'the user menu is built in one place');
        preg_match_all("/h\('(a|button)', \{ ([^}]*)\}/", $m[1], $items, PREG_SET_ORDER);
        $this->assertSame(5, count($items));
        foreach ($items as $item) { $this->assertContains("class: 'btn btn--quiet", $item[2]); }
        $this->assertContains("h('button', { type: 'button', class: 'btn btn--quiet', onClick: onLogout }, fa.nav.logout)", $shell);
        $css = $this->read('public/assets/css/layout.css');
        $this->assertNotContains('.user-menu a ', $css);
        $this->assertContains('.user-menu .btn[aria-current="page"]', $css);
    }
}
