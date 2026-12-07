<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** One active session per student: the newest sign-in wins. Administrators are not limited. */
final class OneDeviceTest extends ApiTestCase
{
    private const EMAIL = 'one@example.test';

    private function code(Client $c): string
    {
        $r = $c->get('/api/auth/me');
        return $r->status === 200 ? 'OK' : $r->status . ' ' . ($r->decoded()['error']['code'] ?? '');
    }

    private function live(): int
    {
        return $this->count('SELECT COUNT(*) FROM sessions WHERE user_id = ? AND revoked_at IS NULL', [$this->userId(self::EMAIL)]);
    }

    public function testTheSecondDeviceSignsTheFirstOneOut(): void
    {
        $first = $this->student(self::EMAIL);
        $second = $this->client('10.9.0.2');
        $this->assertSame(200, $second->login(self::EMAIL)->status);
        $this->assertSame(['401 SESSION_REPLACED', 'OK', 1], [$this->code($first), $this->code($second), $this->live()]);
        $this->assertSame('401 SESSION_REPLACED', $this->code($first), 'the answer stays the same on later requests');
        $this->assertSame('SESSION_REPLACED', $this->json($first->post('/api/suggestions', []), 401)['error']['code'], 'writes are refused the same way');
        $this->assertSame(204, $first->post('/api/auth/logout')->status);
        $this->assertSame('OK', $this->code($second), 'signing out the old device does not touch the new one');
    }

    public function testEachNewDeviceReplacesThePreviousOne(): void
    {
        $a = $this->student(self::EMAIL); $b = $this->client('10.9.0.2'); $c = $this->client('10.9.0.3');
        $b->login(self::EMAIL); $c->login(self::EMAIL);
        $this->assertSame(['401 SESSION_REPLACED', '401 SESSION_REPLACED', 'OK', 1], [$this->code($a), $this->code($b), $this->code($c), $this->live()]);
        $a->login(self::EMAIL);
        $this->assertSame(['OK', '401 SESSION_REPLACED', 1], [$this->code($a), $this->code($c), $this->live()], 'the newest sign-in wins');

        $events = $this->db->all("SELECT * FROM security_events WHERE user_id = ? AND event_type = 'session_revoked'", [$this->userId(self::EMAIL)]);
        $this->assertSame(3, count($events));
        foreach ($events as $e) {
            $meta = json_decode($e['metadata'], true);
            $this->assertSame(['reason', 'sessionId'], array_keys($meta));
            $this->assertSame('replaced', $meta['reason']);
        }
        $dump = json_encode($events, JSON_THROW_ON_ERROR);
        foreach ([self::EMAIL, '10.9.0.', '198.51.100.'] as $private) { $this->assertNotContains($private, $dump); }
    }

    public function testAdministratorsAreNotLimited(): void
    {
        $a = $this->admin(); $b = $this->client('10.9.0.2'); $b->login('admin@example.test');
        $this->assertSame(['OK', 'OK'], [$this->code($a), $this->code($b)]);
    }

    public function testTwoTabsOfOneBrowserShareTheSession(): void
    {
        $tab1 = $this->student(self::EMAIL);
        $tab2 = $this->client(); $tab2->jar = $tab1->jar;
        $this->assertSame(['OK', 'OK', 'OK', 1], [$this->code($tab1), $this->code($tab2), $this->code($tab1), $this->live()]);
        $this->assertSame(200, $tab2->login(self::EMAIL)->status, 'signing in again in the same browser');
        $tab1->jar = $tab2->jar;   // a browser has one cookie jar for all tabs
        $this->assertSame(['OK', 'OK', 1], [$this->code($tab1), $this->code($tab2), $this->live()]);
    }

    public function testOtherEndingsAreNotReportedAsReplaced(): void
    {
        $c = $this->student(self::EMAIL);
        $this->assertSame(401, $this->client()->login(self::EMAIL, 'wrong password here')->status);
        $this->assertSame('OK', $this->code($c), 'a failed sign-in replaces nothing');
        $copy = $this->client(); $copy->jar = $c->jar;
        $c->post('/api/auth/logout');
        $this->assertSame('401 UNAUTHENTICATED', $this->code($copy), 'signed out');
        $c->login(self::EMAIL);
        AryaHub\Core\Clock::advance('+15 days');
        $this->assertSame('401 UNAUTHENTICATED', $this->code($c), 'expired');
        $this->client()->login(self::EMAIL);
        $this->assertSame('401 UNAUTHENTICATED', $this->code($c), 'an expired session was not replaced');
    }

    /** Two processes sign in at the same moment: both succeed one after the other and exactly one session stays. */
    public function testTwoSignInsAtTheSameTimeLeaveExactlyOneSession(): void
    {
        $old = $this->student(self::EMAIL);
        $holder = new AryaHub\Database\Database(Env::dbConfig('TEST_DB_NAME'));
        $workers = [];
        // While the account row is held, both workers pile up on it; releasing it lets them race.
        $holder->transaction(function () use ($holder, &$workers): void {
            $holder->value('SELECT id FROM users WHERE email = ? FOR UPDATE', [self::EMAIL]);
            for ($i = 0; $i < 2; $i++) {
                $p = proc_open([PHP_BINARY, __DIR__ . '/concurrent-login-worker.php', self::EMAIL], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $workers[] = [$p, $pipes];
            }
            $waiting = 0;
            for ($i = 0; $i < 300 && $waiting < 2; $i++) {
                usleep(100000);
                $waiting = (int) $holder->value("SELECT COUNT(*) FROM information_schema.processlist WHERE id <> CONNECTION_ID() AND info LIKE 'SELECT role FROM users%FOR UPDATE'");
            }
            $this->assertSame(2, $waiting, 'both sign-ins wait on the account row');
        });
        $clients = [];
        foreach ($workers as [$p, $pipes]) {
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            proc_close($p);
            $res = json_decode($out, true);
            $this->assertSame(200, $res['status'] ?? null, "worker failed: $out $err");
            $c = $this->client(); $c->jar = $res['jar'];
            $clients[] = $c;
        }
        $this->assertSame(1, $this->live());
        $codes = array_map($this->code(...), $clients);
        sort($codes);
        $this->assertSame(['401 SESSION_REPLACED', 'OK'], $codes);
        $this->assertSame('401 SESSION_REPLACED', $this->code($old));
    }

    public function testThePagesSayTheRuleAndTheReason(): void
    {
        $js = dirname(__DIR__) . '/public/assets/js/';
        $read = static fn(string $f): string => (string) file_get_contents($js . $f);
        $this->assertContains("SESSION_REPLACED: 'با دستگاه دیگری وارد شدید و این نشست بسته شد.'", $read('core/fa.js'));
        $this->assertContains("oneDevice: 'هر حساب فقط روی یک دستگاه فعال است؛ با ورود در دستگاه دیگر، دستگاه قبلی خارج می‌شود.'", $read('core/fa.js'));
        foreach (['login', 'register'] as $page) { $this->assertContains('fa.auth.oneDevice', $read("pages/auth/$page.js")); }
        $this->assertContains('return error.code;', $read('core/auth.js'));
        // At start-up and during navigation alike: the sign-in page with the reason, never an error card with a useless retry.
        $this->assertContains("if (ended === 'SESSION_REPLACED') { window.location.hash = hrefFor('/login', replacedQuery()); }", $read('main.js'));
        $this->assertContains("if (replaced) { router.go('/login', replacedQuery()); }", $read('main.js'));
        $this->assertContains("if (id !== renderId || error?.code === 'SESSION_REPLACED') { return; }", $read('main.js'));
        $this->assertContains("query.reason === 'replaced'", $read('pages/auth/login.js'));
        $this->assertContains('fa.errors.SESSION_REPLACED', $read('pages/auth/login.js'));
        $this->assertContains("const replaced = error.code === 'SESSION_REPLACED';", $read('main.js'));
    }
}
