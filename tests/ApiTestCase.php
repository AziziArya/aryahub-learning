<?php
declare(strict_types=1);

use AryaHub\App;
use AryaHub\Core\Clock;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Modules\Auth\Mailer;

final class FakeMailer implements Mailer
{
    /** @var list<array{to: string, link: string}> */
    public array $sent = [];
    public function sendPasswordReset(string $to, string $link): void { $this->sent[] = ['to' => $to, 'link' => $link]; }
}

/** A browser stand-in with its own cookie jar and IP: two Clients behave like two devices. */
final class Client
{
    /** @var array<string, string> */
    public array $jar = [];

    public function __construct(private readonly \AryaHub\Http\Kernel $kernel, public string $ua = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/120.0 Safari/537.36', private string $ip = '203.0.113.10') {}

    /** @param array<string, string> $headers */
    public function call(string $method, string $path, mixed $body = null, array $headers = []): Response
    {
        $h = array_change_key_case($headers, CASE_LOWER) + ['user-agent' => $this->ua];
        $raw = '';
        if ($body !== null) { $raw = json_encode($body, JSON_THROW_ON_ERROR); $h['content-type'] ??= 'application/json'; }
        $q = [];
        if (str_contains($path, '?')) { [$path, $qs] = explode('?', $path, 2); parse_str($qs, $q); }
        $res = $this->kernel->handle(new Request($method, $path, array_map('strval', $q), $h, $this->jar, $raw, $this->ip));
        foreach ($res->cookies as $c) {
            if ($c['value'] === '' || ($c['options']['expires'] ?? 1) <= time()) { unset($this->jar[$c['name']]); } else { $this->jar[$c['name']] = $c['value']; }
        }
        return $res;
    }

    public function get(string $p): Response { return $this->call('GET', $p); }
    public function post(string $p, mixed $b = []): Response { return $this->call('POST', $p, $b); }
    public function put(string $p, mixed $b): Response { return $this->call('PUT', $p, $b); }
    public function patch(string $p, mixed $b): Response { return $this->call('PATCH', $p, $b); }
    public function delete(string $p): Response { return $this->call('DELETE', $p); }
    public function register(string $email, string $name = 'Test User', string $pw = 'correct horse battery'): Response { return $this->post('/api/auth/register', ['email' => $email, 'password' => $pw, 'displayName' => $name, 'inviteCode' => 'invite-123']); }
    public function login(string $email, string $pw = 'correct horse battery'): Response { return $this->post('/api/auth/login', ['email' => $email, 'password' => $pw]); }
}

abstract class ApiTestCase extends TestCase
{
    public const PW = 'correct horse battery';
    /** @var array<string, mixed> */
    protected array $app;
    protected AryaHub\Database\Database $db;
    protected FakeMailer $mailer;
    private int $n = 0;

    public function setUp(): void
    {
        $this->db = Env::db();
        Env::truncateData($this->db);
        Clock::freeze(null);
        $this->boot();
    }

    public function tearDown(): void { Clock::freeze(null); }

    /** @param array<string, mixed> $over */
    protected function boot(array $over = []): void
    {
        $this->mailer = new FakeMailer();
        $cfg = Env::config($over + ['registration_invite_code' => 'invite-123', 'rate_limit_enabled' => false, 'password' => ['algo' => 'argon2id', 'memory_kib' => 8, 'time_cost' => 1], 'mail' => ['driver' => 'log'], 'password_reset_email' => true]);   // the e-mail flow is off by default; its tests switch it on
        $this->app = App::build($cfg, $this->db, new AryaHub\Core\Logger(sys_get_temp_dir() . '/aryahub-test-logs'), null, $this->mailer);
    }

    protected function client(string $ip = '203.0.113.10', string $ua = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/120.0 Safari/537.36'): Client { return new Client($this->app['kernel'], $ua, $ip); }

    protected function student(?string $email = null, string $name = 'Student'): Client
    {
        $c = $this->client('198.51.100.' . (++$this->n));
        $email ??= 'student' . $this->n . '@example.test';
        // Registration needs a first and a last name; most fixtures use one-word names, so register with two words and store the short one.
        $full = count(array_filter(explode(' ', trim($name)))) >= 2;
        $r = $c->register($email, $full ? $name : $name . ' Tester');
        $this->assertSame(201, $r->status, 'register ' . $r->body);
        if (!$full) { $this->db->exec('UPDATE users SET display_name = ? WHERE id = ?', [$name, $this->json($r, 201)['user']['id']]); }
        return $c;
    }

    protected function admin(string $email = 'admin@example.test'): Client
    {
        $this->app['auth']->provisionUser($email, self::PW, 'Admin', 'admin');
        $c = $this->client('192.0.2.' . (++$this->n));
        $this->assertSame(200, $c->login($email)->status);
        return $c;
    }

    protected function userId(string $email): string { return (string) $this->db->value('SELECT id FROM users WHERE email = ?', [$email]); }

    /** @return array<string, mixed> a valid quiz definition covering all four question types */
    protected function sampleQuiz(array $settings = []): array
    {
        return [
            'title' => 'Networking basics', 'description' => 'Warm-up', 'difficulty' => 'easy', 'estimated_duration_minutes' => 5,
            'settings' => $settings,
            'questions' => [
                ['id' => 'q1', 'type' => 'single_choice', 'prompt' => 'Which layer routes packets?', 'explanation' => 'Layer 3 is the network layer.', 'points' => 2,
                    'options' => [['text' => 'Physical'], ['text' => 'Network', 'correct' => true], ['text' => 'Application']]],
                ['id' => 'q2', 'type' => 'multiple_choice', 'prompt' => 'Pick the private IPv4 ranges', 'explanation' => 'RFC 1918.',
                    'options' => [['text' => '10.0.0.0/8', 'correct' => true], ['text' => '8.8.8.0/24'], ['text' => '192.168.0.0/16', 'correct' => true]]],
                ['id' => 'q3', 'type' => 'true_false', 'prompt' => 'TCP is connectionless.', 'correct_answer' => false, 'explanation' => 'UDP is connectionless.'],
                ['id' => 'q4', 'type' => 'short_answer', 'prompt' => 'Default HTTPS port?', 'accepted_answers' => ['443'], 'explanation' => 'TLS over TCP 443.'],
            ],
        ];
    }

    /** Creates and publishes an official quiz through the admin API. @return string quiz id */
    protected function publishQuiz(Client $admin, ?array $def = null): string
    {
        $r = $admin->post('/api/admin/quizzes', ['definition' => $def ?? $this->sampleQuiz()]);
        $this->assertSame(201, $r->status, 'create quiz ' . $r->body);
        $id = $r->decoded()['quizId'];
        $this->assertSame(200, $admin->post("/api/admin/quizzes/$id/publish")->status);
        return $id;
    }

    /** @return array<string, mixed> */
    protected function json(Response $r, int $status = 200): array
    {
        $this->assertSame($status, $r->status, 'unexpected status, body: ' . $r->body);
        return $r->decoded() ?? [];
    }

    protected function count(string $sql, array $p = []): int { return (int) $this->db->value($sql, $p); }

    /** Starts the sample quiz, answers all four questions (right or wrong, or none) and submits. @return array<string, mixed> the result */
    protected function takeQuiz(Client $s, string $quizId, bool $correct = true, bool $answer = true): array
    {
        $a = $this->json($s->post("/api/quizzes/$quizId/attempts"), 201)['attempt'];
        $opt = function (array $q, string $text): string { foreach ($q['options'] as $o) { if ($o['text'] === $text) { return $o['id']; } } $this->fail("no option $text"); };
        foreach ($answer ? $a['questions'] : [] as $q) {
            $p = $q['prompt'];
            $ans = str_starts_with($p, 'Which layer') ? ['optionIds' => [$opt($q, $correct ? 'Network' : 'Physical')]]
                : (str_starts_with($p, 'Pick') ? ['optionIds' => $correct ? [$opt($q, '10.0.0.0/8'), $opt($q, '192.168.0.0/16')] : [$opt($q, '8.8.8.0/24')]]
                : (str_starts_with($p, 'TCP') ? ['optionIds' => [$opt($q, $correct ? 'False' : 'True')]] : ['text' => $correct ? '443' : '80']));
            $this->assertSame(200, $s->put("/api/attempts/{$a['attemptId']}/answers/{$q['id']}", ['answer' => $ans])->status);
        }
        return $this->json($s->post("/api/attempts/{$a['attemptId']}/submit"))['result'];
    }

    /** Total XP in the ledger for a user (read straight from the database, not through the API under test). */
    protected function xpOf(string $email): int { return (int) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM xp_events WHERE user_id = ?', [$this->userId($email)]); }

    protected function freezeAt(string $t): void { Clock::freeze(new DateTimeImmutable($t, new DateTimeZone('UTC'))); }
}
