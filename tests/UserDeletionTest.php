<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Http\Response;
use AryaHub\Modules\Admin\DeletedAccount;
use AryaHub\Modules\Analytics\DatasetExporter;
use AryaHub\Modules\Auth\PersonName;

/** Complete deletion of a student account by an admin: what goes, what is handed over, what stays, who may do it. */
final class UserDeletionTest extends ApiTestCase
{
    private const WINDOW = 'from=2026-05-01T00:00:00Z&to=2026-05-11T00:00:00Z';

    private function remove(Client $adm, string $id, string $confirm): Response
    {
        return $adm->call('DELETE', "/api/admin/users/$id", ['confirmEmail' => $confirm]);
    }

    /** @return list<array{0: string, 1: string}> every [table, column] with a foreign key to users.id, read from the database itself */
    private function userReferences(): array
    {
        $rows = $this->db->all("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'users' AND REFERENCED_COLUMN_NAME = 'id' ORDER BY TABLE_NAME, COLUMN_NAME");
        return array_map(static fn(array $r): array => [(string) $r['t'], (string) $r['c']], $rows);
    }

    /** @return array<string, int> rows per table.column that point at the user */
    private function pointingAt(string $userId): array
    {
        $out = [];
        foreach ($this->userReferences() as [$t, $c]) { $out["$t.$c"] = $this->count("SELECT COUNT(*) FROM `$t` WHERE `$c` = ?", [$userId]); }
        return $out;
    }

    public function testDeletingAStudentRemovesEveryRowThatPointsAtThem(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
        $victim = $this->student('del@example.test', 'Zebrina Quillfeather'); $keep = $this->student('keep@example.test', 'Keep Student');
        $id = $this->userId('del@example.test'); $keepId = $this->userId('keep@example.test');
        $analyticsId = (string) $this->db->value('SELECT analytics_id FROM users WHERE id = ?', [$id]);
        $this->takeQuiz($victim, $quiz, true); $this->takeQuiz($keep, $quiz, false);
        $this->json($victim->post('/api/workspace/tasks', ['title' => 'task']), 201);
        $this->json($victim->post('/api/workspace/notes', ['title' => 'note', 'content' => 'text']), 201);
        $this->json($victim->post('/api/workspace/goals', ['title' => 'goal', 'targetValue' => 5]), 201);
        $this->json($victim->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201);
        $this->json($victim->post('/api/feedback', ['category' => 'bug', 'title' => 'Quiz freezes', 'message' => 'It stops at question 3.']), 201);
        $this->client('198.51.100.90')->login('del@example.test', 'wrong password here');

        $before = $this->pointingAt($id);
        $this->assertTrue(count($before) >= 20, 'the foreign keys to users were found: ' . count($before));
        foreach (['quiz_attempts.user_id', 'xp_events.user_id', 'analytics_events.user_id', 'security_events.user_id', 'devices.user_id', 'sessions.user_id', 'tasks.user_id', 'notes.user_id',
                  'goals.user_id', 'focus_sessions.user_id', 'feedback.user_id', 'user_preferences.user_id', 'group_memberships.user_id'] as $k) {
            $this->assertTrue($before[$k] > 0, "the test data reaches $k");
        }
        $this->assertTrue($this->count('SELECT COUNT(*) FROM quiz_answers WHERE attempt_id IN (SELECT id FROM quiz_attempts WHERE user_id = ?)', [$id]) > 0);
        $keepBefore = $this->pointingAt($keepId);
        $otherAttempts = $this->count('SELECT COUNT(*) FROM quiz_attempts WHERE user_id <> ?', [$id]);

        $this->assertSame(['allowed' => true, 'blockers' => [], 'quizzesDeleted' => 0, 'quizzesArchived' => 0], $this->json($adm->get("/api/admin/users/$id"))['user']['deletion']);
        $this->assertSame(204, $this->remove($adm, $id, ' DEL@Example.test ')->status, 'the confirmation ignores case and surrounding spaces');

        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM users WHERE id = ?', [$id]));
        foreach ($this->pointingAt($id) as $where => $n) { $this->assertSame(0, $n, "nothing in $where points at the deleted account"); }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_answers WHERE attempt_id NOT IN (SELECT id FROM quiz_attempts)'), 'no orphan answers');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM answer_saves WHERE attempt_id NOT IN (SELECT id FROM quiz_attempts)'), 'no orphan answer history');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM note_links WHERE note_id NOT IN (SELECT id FROM notes)'));
        $this->assertSame($otherAttempts, $this->count('SELECT COUNT(*) FROM quiz_attempts'), 'only the account\'s attempts went');
        $this->assertSame($keepBefore, $this->pointingAt($keepId), 'another student keeps everything');
        $this->assertSame(401, $victim->get('/api/auth/me')->status, 'the session is gone');
        $this->assertSame(401, $this->client()->login('del@example.test')->status, 'and so is the account');
        $this->assertSame(404, $adm->get("/api/admin/users/$id")->status);
        $this->assertSame(404, $this->remove($adm, $id, 'del@example.test')->status, 'a second delete finds nothing');

        // The audit entry: internal id, time, counts. No e-mail and no name anywhere in the logs, events or exports.
        $audit = $this->db->all("SELECT actor_user_id, entity_type, entity_id, metadata FROM audit_log WHERE action = 'user.deleted'");
        $this->assertSame([[$this->userId('admin@example.test'), 'user', $id, ['quizzesDeleted' => 0, 'quizzesArchived' => 0]]],
            array_map(static fn(array $r): array => [$r['actor_user_id'], $r['entity_type'], $r['entity_id'], json_decode((string) $r['metadata'], true)], $audit));
        $private = ['del@example.test', 'Zebrina', 'Quillfeather', $analyticsId];
        foreach (['audit_log', 'security_events', 'analytics_events', 'xp_events'] as $t) {
            $dump = json_encode($this->db->all("SELECT * FROM `$t`"), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            foreach ($private as $p) { $this->assertNotContains($p, $dump, "$t holds '$p'"); }
        }
        foreach (array_keys(DatasetExporter::COLUMNS) as $ds) {
            $r = $adm->get("/api/admin/export/$ds?" . self::WINDOW . '&format=json');
            if ($r->status === 409) { continue; }   // answer_events before migration 010
            $this->assertSame(200, $r->status, $ds);
            foreach ($private as $p) { $this->assertNotContains($p, $r->contents(), "export $ds holds '$p'"); }
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM users WHERE email = ?', [DeletedAccount::EMAIL]), 'nothing was handed over, so no placeholder account was created');
    }

    public function testQuizzesOthersNeverSawAreDeletedAndUsedOnesGoToThePlaceholder(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $cr = $this->student('cr@example.test', 'Quiz Maker'); $crId = $this->userId('cr@example.test');
        $other = $this->student('other@example.test', 'Other Student');
        $draft = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $pending = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($cr->post("/api/my/quizzes/$pending/submit-for-review"));
        $live = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($cr->post("/api/my/quizzes/$live/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$live/approve", []));
        $this->takeQuiz($other, $live, true);
        $this->assertTrue(in_array($other->post("/api/quizzes/$live/rating", ['rating' => 5])->status, [200, 201], true));
        $this->assertSame(201, $other->post("/api/quizzes/$live/reports", ['reason' => 'Spam content'])->status);
        $attempt = (string) $this->db->value('SELECT id FROM quiz_attempts WHERE user_id = ?', [$this->userId('other@example.test')]);
        $versions = $this->count('SELECT COUNT(*) FROM quiz_versions WHERE quiz_id = ?', [$live]);

        $d = $this->json($adm->get("/api/admin/users/$crId"))['user'];
        $this->assertSame([3, 1, 2, 1], [$d['activity']['createdQuizzes'], $d['activity']['publishedQuizzes'], $d['deletion']['quizzesDeleted'], $d['deletion']['quizzesArchived']]);
        $this->assertSame(204, $this->remove($adm, $crId, 'cr@example.test')->status);

        foreach ([$draft, $pending] as $gone) {
            $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quizzes WHERE id = ?', [$gone]), 'a quiz nobody saw is deleted');
            $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_versions WHERE quiz_id = ?', [$gone]));
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM questions WHERE quiz_version_id NOT IN (SELECT id FROM quiz_versions)'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM question_options WHERE question_id NOT IN (SELECT id FROM questions)'));
        $this->assertSame([], $this->json($adm->get('/api/admin/moderation/queue'))['queue'], 'the pending quiz left the moderation queue');

        $ph = $this->db->one('SELECT id, email, display_name, role, account_status, password_hash FROM users WHERE email = ?', [DeletedAccount::EMAIL]);
        $this->assertTrue($ph !== null, 'the placeholder exists');
        $this->assertSame([PersonName::DELETED, 'student', 'disabled'], [$ph['display_name'], $ph['role'], $ph['account_status']]);
        $z = $this->db->one('SELECT created_by, status, pending_review_version, reviewed_by FROM quizzes WHERE id = ?', [$live]);
        $this->assertSame([$ph['id'], 'archived', null], [$z['created_by'], $z['status'], $z['pending_review_version']], 'the used quiz is archived under the placeholder');
        $this->assertSame($versions, $this->count('SELECT COUNT(*) FROM quiz_versions WHERE quiz_id = ? AND created_by = ?', [$live, $ph['id']]));
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_attempts WHERE id = ?', [$attempt]), 'the other student keeps the attempt');
        $this->assertSame(200, $other->get("/api/attempts/$attempt/result")->status, 'and can still read the result');
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = ?', [$live]), 'the other student\'s rating stays');
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_reports WHERE quiz_id = ?', [$live]));
        $this->assertSame(404, $other->get("/api/quizzes/$live")->status, 'an archived quiz is not offered any more');
        $this->assertSame([], array_keys(array_column($this->json($other->get('/api/quizzes?type=community'))['quizzes'], null, 'id')));
        $this->assertSame(PersonName::DELETED, PersonName::forOthers(PersonName::DELETED), 'the placeholder name is never shortened');

        // A later deletion with nothing to hand over reuses the account and creates no second one.
        $this->student('plain@example.test', 'Plain Student');
        $this->assertSame(204, $this->remove($adm, $this->userId('plain@example.test'), 'plain@example.test')->status);
        $this->assertSame([1, $ph['id']], [$this->count('SELECT COUNT(*) FROM users WHERE email = ?', [DeletedAccount::EMAIL]), $this->db->value('SELECT id FROM users WHERE email = ?', [DeletedAccount::EMAIL])]);
    }

    public function testThePlaceholderCannotSignInAndIsInvisibleEverywhere(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $cr = $this->student('cr@example.test', 'Quiz Maker'); $other = $this->student('other@example.test', 'Other Student');
        $live = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($cr->post("/api/my/quizzes/$live/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$live/approve", []));
        $this->takeQuiz($other, $live, true);
        $this->assertSame(204, $this->remove($adm, $this->userId('cr@example.test'), 'cr@example.test')->status);
        $ph = (string) $this->db->value('SELECT id FROM users WHERE email = ?', [DeletedAccount::EMAIL]);
        $analytics = (string) $this->db->value('SELECT analytics_id FROM users WHERE id = ?', [$ph]);

        foreach (['password', 'correct horse battery', '!', DeletedAccount::PASSWORD_HASH] as $pw) {
            $r = $this->client()->login(DeletedAccount::EMAIL, $pw);
            $this->assertSame(401, $r->status, 'no password signs in as the placeholder: ' . var_export($pw, true));
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM sessions WHERE user_id = ?', [$ph]));
        $this->assertSame(202, $this->client()->post('/api/auth/forgot-password', ['email' => DeletedAccount::EMAIL])->status);
        $this->assertSame(0, count($this->mailer->sent), 'nothing is mailed');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = ?', [$ph]), 'no reset link for a disabled account');

        $this->assertSame(0, $this->json($adm->get('/api/admin/users?q=aryahub.invalid'))['total'], 'not in the admin list');
        $this->assertNotContains(DeletedAccount::EMAIL, $adm->get('/api/admin/users?pageSize=100')->body);
        $this->assertSame(404, $adm->get("/api/admin/users/$ph")->status);
        $this->assertSame(404, $adm->patch("/api/admin/users/$ph", ['accountStatus' => 'active'])->status, 'it cannot be re-enabled');
        $this->assertSame(404, $this->remove($adm, $ph, DeletedAccount::EMAIL)->status);
        $this->assertSame('disabled', $this->db->value('SELECT account_status FROM users WHERE id = ?', [$ph]));

        foreach (['/api/leaderboard?period=all', '/api/leaderboard/creators', '/api/leaderboard'] as $path) {
            $body = $other->get($path)->body;
            $this->assertNotContains($ph, $body, "$path does not list the placeholder");
            $this->assertNotContains(PersonName::DELETED, $body, $path);
        }
        foreach (array_keys(DatasetExporter::COLUMNS) as $ds) {
            $r = $adm->get("/api/admin/export/$ds?" . self::WINDOW . '&format=json');
            if ($r->status === 409) { continue; }
            $this->assertNotContains($analytics, $r->contents(), "export $ds does not list the placeholder");
        }
    }

    public function testWhoMayDeleteWhom(): void
    {
        $adm = $this->admin(); $adm2 = $this->admin('second@example.test');
        $s = $this->student('s@example.test', 'Some Student'); $t = $this->student('t@example.test', 'Another Student');
        $sid = $this->userId('s@example.test'); $tid = $this->userId('t@example.test'); $aid = $this->userId('admin@example.test'); $a2 = $this->userId('second@example.test');
        $code = fn(Response $r): string => $r->decoded()['error']['code'] ?? '';

        $this->assertSame(401, $this->remove($this->client(), $sid, 's@example.test')->status);
        $this->assertSame(403, $this->remove($s, $tid, 't@example.test')->status, 'a student cannot delete');
        $this->assertSame('CANNOT_DELETE_SELF', $code($this->remove($adm, $aid, 'admin@example.test')), 'not yourself');
        $r = $this->remove($adm, $a2, 'second@example.test');
        $this->assertSame([409, 'USER_NOT_STUDENT'], [$r->status, $code($r)], 'not an administrator, so the last one can never be removed');
        $this->assertSame(404, $this->remove($adm, '00000000-0000-4000-8000-000000000000', 'x@example.test')->status);
        $this->assertSame(400, $this->remove($adm, 'not-a-uuid', 'x@example.test')->status);

        $r = $this->remove($adm, $sid, 'other@example.test');
        $this->assertSame([400, 'EMAIL_CONFIRMATION_MISMATCH'], [$r->status, $code($r)], 'the e-mail must be typed again');
        $this->assertSame(400, $adm->call('DELETE', "/api/admin/users/$sid", [])->status, 'no confirmation');
        $this->assertSame(400, $adm->call('DELETE', "/api/admin/users/$sid", null)->status, 'no body at all');
        $this->assertSame(400, $adm->call('DELETE', "/api/admin/users/$sid", ['confirmEmail' => 's@example.test', 'deleteOwnQuizzes' => true])->status, 'there is no option to delete the quizzes others used');
        $this->assertSame(400, $adm->call('DELETE', "/api/admin/users/$sid", ['confirmEmail' => ['s@example.test']])->status);
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM users WHERE id = ?', [$sid]), 'every refusal left the account alone');
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM audit_log WHERE action = 'user.deleted'"), 'and wrote nothing');

        $this->assertSame(200, $adm->patch("/api/admin/users/$sid", ['accountStatus' => 'suspended'])->status);
        $this->assertSame(204, $this->remove($adm, $sid, 's@example.test')->status, 'a suspended account can be deleted');
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM users WHERE id = ?', [$tid]));
    }

    public function testAFormerAdminCanBeDeletedAfterDemotionAndTheirOfficialContentStays(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin(); $b = $this->admin('second@example.test'); $bid = $this->userId('second@example.test');
        $quiz = $this->publishQuiz($b);
        $s = $this->student('s@example.test', 'Some Student'); $this->takeQuiz($s, $quiz, true);
        $this->assertSame(200, $adm->patch("/api/admin/users/$bid", ['role' => 'student'])->status);
        $this->assertSame(204, $this->remove($adm, $bid, 'second@example.test')->status);
        $ph = (string) $this->db->value('SELECT id FROM users WHERE email = ?', [DeletedAccount::EMAIL]);
        $z = $this->db->one('SELECT created_by, status, quiz_type FROM quizzes WHERE id = ?', [$quiz]);
        $this->assertSame([$ph, 'published', 'official'], [$z['created_by'], $z['status'], $z['quiz_type']], 'official content stays live under the placeholder');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_versions WHERE created_by = ?', [$bid]));
        foreach ($this->pointingAt($bid) as $where => $n) { $this->assertSame(0, $n, $where); }
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ?', [$this->userId('s@example.test')]));
        $this->assertSame(0, $this->count("SELECT COUNT(*) FROM audit_log WHERE actor_user_id IS NOT NULL AND actor_user_id = ?", [$bid]));
        $this->assertTrue($this->count('SELECT COUNT(*) FROM audit_log WHERE actor_user_id IS NULL') > 0, 'the audit rows of the deleted admin stay, with the actor cleared by the foreign key');
    }
}
