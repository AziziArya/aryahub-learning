<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Http\Response;
use AryaHub\Modules\Analytics\DatasetExporter;
use AryaHub\Modules\Auth\PersonName;

/** 0.3.7: registration asks for a first and a last name (kept in users.display_name, no migration). The name is personal data. */
final class FullNameTest extends ApiTestCase
{
    private const WINDOW = 'from=2026-05-01T00:00:00Z&to=2026-05-11T00:00:00Z';

    private function register(Client $c, string $email, mixed $name): Response
    {
        return $c->post('/api/auth/register', ['email' => $email, 'password' => self::PW, 'displayName' => $name, 'inviteCode' => 'invite-123']);
    }

    private function users(string $email): int { return $this->count('SELECT COUNT(*) FROM users WHERE email = ?', [$email]); }

    public function testRegistrationNeedsAFirstAndALastName(): void
    {
        foreach (['Ada', 'آریا', '   Ada   ', '123 456', '- -', "\u{200C} \u{200C}"] as $i => $bad) {
            $email = "one$i@example.test";
            $r = $this->register($this->client(), $email, $bad);
            $this->assertSame(400, $r->status, 'name ' . json_encode($bad));
            $this->assertSame('FULL_NAME_REQUIRED', $r->decoded()['error']['code'], 'name ' . json_encode($bad));
            $this->assertSame(0, $this->users($email), 'no account is created');
        }
        foreach (['', '   ', "\t\n", 123, null, ['Ada', 'Lovelace']] as $i => $bad) {
            $r = $this->register($this->client(), "bad$i@example.test", $bad);
            $this->assertSame(400, $r->status, 'name ' . json_encode($bad));
            $this->assertSame('VALIDATION_ERROR', $r->decoded()['error']['code'], 'name ' . json_encode($bad));
            $this->assertSame(0, $this->users("bad$i@example.test"));
        }
        $this->assertSame(201, $this->register($this->client(), 'ok@example.test', 'آریا عزیزی')->status);
        $this->assertSame('آریا عزیزی', $this->db->value('SELECT display_name FROM users WHERE email = ?', ['ok@example.test']));
    }

    public function testTheNameIsNormalizedAndLimited(): void
    {
        $cases = [
            "  Ada \t\n  Lovelace  " => 'Ada Lovelace',                 // whitespace runs collapse
            "Ada\x00 Love\x07lace" => 'Ada Lovelace',                    // control characters are removed
            "آریا\u{200F} عزیزی\u{200E}" => 'آریا عزیزی',               // bidi marks are removed
            "می\u{200C}خواهم تست" => "می\u{200C}خواهم تست",              // the ZWNJ of Persian stays
            "Ada\u{00A0}Lovelace" => 'Ada Lovelace',                     // no-break space is a space
        ];
        $n = 0;
        foreach ($cases as $sent => $stored) {
            $email = 'n' . (++$n) . '@example.test';
            $this->assertSame(201, $this->register($this->client(), $email, $sent)->status, json_encode($sent));
            $this->assertSame($stored, $this->db->value('SELECT display_name FROM users WHERE email = ?', [$email]), json_encode($sent));
        }
        $sixty = str_repeat('a', 30) . ' ' . str_repeat('b', 29);
        $this->assertSame(PersonName::MAX, mb_strlen($sixty));
        $this->assertSame(201, $this->register($this->client(), 'max@example.test', $sixty)->status, 'sixty characters fit');
        $r = $this->register($this->client(), 'long@example.test', $sixty . 'c');
        $this->assertSame([400, 'VALIDATION_ERROR', 'displayName'], [$r->status, $r->decoded()['error']['code'], $r->decoded()['error']['details'][0]['field'] ?? null]);
        $this->assertSame(0, $this->users('long@example.test'));
    }

    public function testTheHelperCountsWordsWithLetters(): void
    {
        $this->assertTrue(PersonName::isFullName('Ada Lovelace'));
        $this->assertTrue(PersonName::isFullName('علی اکبر رضایی'));
        $this->assertFalse(PersonName::isFullName('Ada'));
        $this->assertFalse(PersonName::isFullName(''));
        $this->assertFalse(PersonName::isFullName('Ada 2'));
        $this->assertSame('', PersonName::normalize("\xFF\xFE"));
    }

    public function testExistingAccountsKeepTheirNamesUntilTheOwnerOrAnAdminChangesThem(): void
    {
        $adm = $this->admin();
        $old = $this->student('old@example.test', 'Ada');               // a one-word name from before the rule
        $this->assertSame('Ada', $this->json($old->get('/api/auth/me'))['user']['displayName']);
        $this->assertSame('Admin', $this->json($adm->get('/api/auth/me'))['user']['displayName']);
        $this->assertSame(200, $old->login('old@example.test')->status, 'an old account still signs in');   // same browser: a student has one session
        $this->assertSame(200, $old->patch('/api/me', ['timezone' => 'Asia/Tehran'])->status, 'the profile can still be saved');
        $this->assertSame('Ada', $this->db->value('SELECT display_name FROM users WHERE email = ?', ['old@example.test']));
        $id = (string) $this->db->value('SELECT id FROM users WHERE email = ?', ['old@example.test']);
        $this->assertSame(200, $adm->patch("/api/admin/users/$id", ['accountStatus' => 'active'])->status, 'an admin edit that does not touch the name leaves it');
        $this->assertSame('Ada', $this->db->value('SELECT display_name FROM users WHERE id = ?', [$id]));
    }

    public function testTheFullNameNeverReachesExportsEventsOrLogs(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $c = $this->client('198.51.100.77');
        $this->assertSame(201, $this->register($c, 'zed@example.test', 'Zebrina Quillfeather')->status);
        $c->patch('/api/me', ['displayName' => 'Zebrina Quillfeather-Smith', 'timezone' => 'Asia/Tehran']);
        $c->post('/api/auth/logout');
        $this->client('198.51.100.78')->login('zed@example.test', 'wrong password here');
        $this->assertSame(200, $c->login('zed@example.test')->status);
        $quiz = $this->publishQuiz($adm);
        $a = $this->json($c->post("/api/quizzes/$quiz/attempts"), 201)['attempt'];
        $q = $a['questions'][0];
        $c->put("/api/attempts/{$a['attemptId']}/answers/{$q['id']}", ['answer' => ['optionIds' => [$q['options'][0]['id']]], 'visibleMs' => 10]);
        $c->post("/api/attempts/{$a['attemptId']}/submit", ['answers' => [$q['id'] => ['optionIds' => [$q['options'][1]['id']]]]]);

        $markers = ['Zebrina', 'Quillfeather'];
        // Raw tables that feed the research export, the analytics and both logs.
        foreach (['analytics_events', 'audit_log', 'security_events', 'xp_events'] as $t) {
            $exists = $this->count('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t]);
            if ($exists === 0) { continue; }
            $dump = json_encode($this->db->all("SELECT * FROM $t"), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            foreach ($markers as $m) { $this->assertNotContains($m, $dump, "$t holds the name"); }
        }
        $this->assertTrue($this->count('SELECT COUNT(*) FROM analytics_events') > 0, 'the scan looked at real events');
        $this->assertTrue($this->count('SELECT COUNT(*) FROM security_events') > 0, 'the scan looked at real security events');
        // Every dataset the admin can export, in both formats.
        foreach (array_keys(DatasetExporter::COLUMNS) as $ds) {
            foreach (['csv', 'json'] as $format) {
                $r = $adm->get("/api/admin/export/$ds?" . self::WINDOW . "&format=$format");
                if ($r->status === 409) { continue; }       // answer_events before migration 010
                $this->assertSame(200, $r->status, "$ds/$format: " . $r->body);
                foreach ($markers as $m) { $this->assertNotContains($m, $r->contents(), "$ds/$format holds the name"); }
            }
        }
    }

    public function testEditingTheNameNeedsTwoWordsButTheCurrentNameMayBeSentBack(): void
    {
        $old = $this->student('prof@example.test', 'Ada');                    // a one-word name from before the rule
        $name = fn(): string => (string) $this->db->value('SELECT display_name FROM users WHERE email = ?', ['prof@example.test']);

        $r = $old->patch('/api/me', ['displayName' => 'Grace']);
        $this->assertSame([400, 'FULL_NAME_REQUIRED'], [$r->status, $r->decoded()['error']['code']], 'another one-word name is refused');
        $r = $old->patch('/api/me', ['displayName' => '   ']);
        $this->assertSame([400, 'VALIDATION_ERROR'], [$r->status, $r->decoded()['error']['code']]);
        $this->assertSame('Ada', $name(), 'a refused change leaves the name');

        $this->assertSame(200, $old->patch('/api/me', ['displayName' => 'Ada', 'timezone' => 'Asia/Tehran'])->status, 'the same name is not a change');
        $this->assertSame(200, $old->patch('/api/me', ['displayName' => "  Ada\t", 'language' => 'fa'])->status, 'the same name with stray spaces is not a change either');
        $this->assertSame('Ada', $name());

        $r = $old->patch('/api/me', ['displayName' => "  Ada \n Lovelace "]);
        $this->assertSame([200, 'Ada Lovelace'], [$r->status, $this->json($r)['user']['displayName']], 'two words are accepted and normalized');
        $this->assertSame(200, $old->patch('/api/me', ['displayName' => "می\u{200C}خواهم تست"])->status, 'the ZWNJ is allowed');
        $r = $old->patch('/api/me', ['displayName' => 'Ada']);
        $this->assertSame([400, 'FULL_NAME_REQUIRED'], [$r->status, $r->decoded()['error']['code']], 'once the name has two words it cannot go back to one');
        $this->assertSame(200, $old->patch('/api/me', ['showOnLeaderboard' => false])->status, 'other settings never need the name');
    }
}
