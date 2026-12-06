<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Http\Response;
use AryaHub\Modules\Admin\DeletedAccount;
use AryaHub\Modules\Analytics\DatasetExporter;
use AryaHub\Modules\Auth\PersonName;
use AryaHub\Modules\Quiz\AnswerHistory;

/** Complete deletion of a student account by an admin: what goes, what is handed over, what stays, who may do it. */
final class UserDeletionTest extends ApiTestCase
{
    private const WINDOW = 'from=2026-05-01T00:00:00Z&to=2026-05-11T00:00:00Z';

    private function remove(Client $adm, string $id, string $confirm): Response
    {
        $r = $adm->call('DELETE', "/api/admin/users/$id", ['confirmEmail' => $confirm]);
        if ($r->status === 500) { $this->fail('DELETE answered 500; the kernel logged: ' . $this->lastUnhandledError()); }   // the response hides the exception, the log does not
        return $r;
    }

    /** The newest "Unhandled error" line of today's test log (class, message, file and line of the swallowed exception). */
    private function lastUnhandledError(): string
    {
        $file = sys_get_temp_dir() . '/aryahub-test-logs/app-' . gmdate('Y-m-d') . '.log';
        $lines = is_file($file) ? preg_grep('/Unhandled error/', file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
        return $lines === [] ? "(no 'Unhandled error' line in $file)" : (string) end($lines);
    }

    private function tableExists(string $table): bool
    {
        return $this->count('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) === 1;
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

        if ($this->tableExists('answer_saves')) { $this->assertTrue($this->count('SELECT COUNT(*) FROM answer_saves WHERE attempt_id IN (SELECT id FROM quiz_attempts WHERE user_id = ?)', [$id]) > 0, 'the test data has answer history'); }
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
        if ($this->tableExists('answer_saves')) { $this->assertSame(0, $this->count('SELECT COUNT(*) FROM answer_saves WHERE attempt_id NOT IN (SELECT id FROM quiz_attempts)'), 'no orphan answer history'); }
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
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM users WHERE ' . str_replace('NOT LIKE', 'LIKE', DeletedAccount::notDeleted())), 'nothing depended on the account, so no anonymised row stays');
    }

    public function testQuizzesOthersNeverSawAreDeletedAndUsedOnesAreArchivedAndTheAccountIsAnonymised(): void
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
        $versions = $this->count('SELECT COUNT(*) FROM quiz_versions WHERE quiz_id = ? AND created_by = ?', [$live, $crId]);
        $analyticsBefore = (string) $this->db->value('SELECT analytics_id FROM users WHERE id = ?', [$crId]);
        $this->assertTrue($versions > 0);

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

        // The account row stays, anonymised in place; nothing in the frozen quiz versions is rewritten.
        $row = $this->db->one('SELECT email, display_name, role, account_status, password_hash, analytics_id, last_login_at FROM users WHERE id = ?', [$crId]);
        $this->assertTrue($row !== null, 'the row stays because the published quiz points at it');
        $this->assertSame([DeletedAccount::emailFor($crId), PersonName::DELETED, 'student', 'disabled', DeletedAccount::PASSWORD_HASH, null],
            [$row['email'], $row['display_name'], $row['role'], $row['account_status'], $row['password_hash'], $row['last_login_at']]);
        $this->assertTrue($row['analytics_id'] !== $analyticsBefore, 'a new analytics id, so old exports cannot be linked to the row');
        foreach (['sessions', 'devices', 'user_preferences', 'group_memberships', 'tasks', 'notes', 'goals', 'user_streaks'] as $t) {
            $this->assertSame(0, $this->count("SELECT COUNT(*) FROM `$t` WHERE user_id = ?", [$crId]), "$t of the account are gone");
        }
        $z = $this->db->one('SELECT created_by, status, pending_review_version, reviewed_by FROM quizzes WHERE id = ?', [$live]);
        $this->assertSame([$crId, 'archived', null, null], [$z['created_by'], $z['status'], $z['pending_review_version'], $z['reviewed_by']], 'the used quiz is archived');
        $this->assertSame($versions, $this->count('SELECT COUNT(*) FROM quiz_versions WHERE quiz_id = ? AND created_by = ?', [$live, $crId]), 'frozen versions are untouched');
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_attempts WHERE id = ?', [$attempt]), 'the other student keeps the attempt');
        $this->assertSame(200, $other->get("/api/attempts/$attempt/result")->status, 'and can still read the result');
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_ratings WHERE quiz_id = ?', [$live]), 'the other student\'s rating stays');
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_reports WHERE quiz_id = ?', [$live]));
        $this->assertSame(404, $other->get("/api/quizzes/$live")->status, 'an archived quiz is not offered any more');
        $this->assertSame([], array_keys(array_column($this->json($other->get('/api/quizzes?type=community'))['quizzes'], null, 'id')));
        $this->assertSame(PersonName::DELETED, PersonName::forOthers(PersonName::DELETED), 'the placeholder name is never shortened');

        // A later deletion with nothing that depends on the account removes the row completely.
        $this->student('plain@example.test', 'Plain Student');
        $this->assertSame(204, $this->remove($adm, $this->userId('plain@example.test'), 'plain@example.test')->status);
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM users WHERE ' . str_replace('NOT LIKE', 'LIKE', DeletedAccount::notDeleted())), 'only the first account left a row');
    }

    public function testAnAnonymisedAccountCannotSignInAndIsInvisibleEverywhere(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $cr = $this->student('cr@example.test', 'Quiz Maker'); $other = $this->student('other@example.test', 'Other Student');
        $live = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($cr->post("/api/my/quizzes/$live/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$live/approve", []));
        $this->takeQuiz($other, $live, true);
        $ph = $this->userId('cr@example.test');
        $this->assertSame(204, $this->remove($adm, $ph, 'cr@example.test')->status);
        $deletedEmail = DeletedAccount::emailFor($ph);
        $analytics = (string) $this->db->value('SELECT analytics_id FROM users WHERE id = ?', [$ph]);

        foreach (['password', 'correct horse battery', '!', DeletedAccount::PASSWORD_HASH] as $pw) {
            foreach ([$deletedEmail, 'cr@example.test'] as $email) {
                $this->assertSame(401, $this->client()->login($email, $pw)->status, 'nobody signs in as the anonymised account: ' . var_export($pw, true));
            }
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM sessions WHERE user_id = ?', [$ph]));
        $this->assertSame(202, $this->client()->post('/api/auth/forgot-password', ['email' => $deletedEmail])->status);
        $this->assertSame(0, count($this->mailer->sent), 'nothing is mailed');
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = ?', [$ph]), 'no reset link for a disabled account');
        $this->assertSame(400, $this->client()->post('/api/auth/register', ['email' => 'someone@' . DeletedAccount::DOMAIN, 'password' => 'correct horse battery staple', 'displayName' => 'Some One', 'inviteCode' => 'invite-123'])->status, 'the reserved domain cannot be registered');

        $this->assertSame(0, $this->json($adm->get('/api/admin/users?q=aryahub.invalid'))['total'], 'not in the admin list');
        $this->assertNotContains($deletedEmail, $adm->get('/api/admin/users?pageSize=100')->body);
        $this->assertSame(404, $adm->get("/api/admin/users/$ph")->status);
        $this->assertSame(404, $adm->patch("/api/admin/users/$ph", ['accountStatus' => 'active'])->status, 'it cannot be re-enabled');
        $this->assertSame(404, $this->remove($adm, $ph, $deletedEmail)->status, 'and cannot be deleted a second time');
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
        $z = $this->db->one('SELECT created_by, status, quiz_type FROM quizzes WHERE id = ?', [$quiz]);
        $this->assertSame([$bid, 'published', 'official'], [$z['created_by'], $z['status'], $z['quiz_type']], 'official content stays live, still pointing at the anonymised row');
        $this->assertSame([DeletedAccount::emailFor($bid), PersonName::DELETED, 'disabled'], array_values($this->db->one('SELECT email, display_name, account_status FROM users WHERE id = ?', [$bid]) ?? []));
        foreach (['sessions.user_id', 'devices.user_id', 'user_preferences.user_id', 'quiz_attempts.user_id', 'xp_events.user_id', 'analytics_events.user_id'] as $k) {
            $this->assertSame(0, $this->pointingAt($bid)[$k], "$k is gone");
        }
        $this->assertSame(1, $this->count('SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ?', [$this->userId('s@example.test')]));
        $this->assertTrue($this->count('SELECT COUNT(*) FROM audit_log WHERE actor_user_id = ?', [$bid]) > 0, 'the audit rows of the former admin stay, with the internal id only');
        $this->assertNotContains('second@example.test', json_encode($this->db->all('SELECT * FROM audit_log'), JSON_THROW_ON_ERROR), 'no e-mail in the audit log');
    }

    public function testAnAnonymisedRowKeepsNoPersonalColumnAndNoRowOfTheCascadeTables(): void
    {
        $this->freezeAt('2026-05-10 10:00:00');
        $adm = $this->admin();
        $cr = $this->student('cr@example.test', 'Quiz Maker'); $other = $this->student('other@example.test', 'Other Student');
        $id = $this->userId('cr@example.test');
        $live = $this->json($cr->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($cr->post("/api/my/quizzes/$live/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$live/approve", []));
        $this->takeQuiz($other, $live, true);
        $this->json($cr->post('/api/workspace/tasks', ['title' => 'task']), 201);
        $this->json($cr->post('/api/workspace/notes', ['title' => 'note', 'content' => 'text']), 201);
        $this->json($cr->post('/api/workspace/goals', ['title' => 'goal', 'targetValue' => 5]), 201);
        $this->json($cr->post('/api/workspace/focus', ['timerType' => 'focus_25']), 201);
        $this->db->exec('UPDATE users SET avatar_ref = ? WHERE id = ?', ['avatars/me.png', $id]);
        $this->db->exec('UPDATE user_preferences SET timezone = ?, language = ? WHERE user_id = ?', ['Asia/Tehran', 'fa', $id]);
        $before = $this->db->one('SELECT analytics_id FROM users WHERE id = ?', [$id]);
        $refs = $this->pointingAt($id);
        foreach (['sessions.user_id', 'devices.user_id', 'tasks.user_id', 'notes.user_id', 'goals.user_id', 'focus_sessions.user_id', 'user_preferences.user_id', 'group_memberships.user_id'] as $k) {
            $this->assertTrue($refs[$k] > 0, "the test data reaches $k");
        }

        $this->assertSame(204, $this->remove($adm, $id, 'cr@example.test')->status);

        // Only the rows that other people's data depends on may still point at the row; every other table, cascade or not, is empty for it.
        $allowed = ['quizzes.created_by', 'quiz_versions.created_by', 'audit_log.actor_user_id'];
        foreach ($this->pointingAt($id) as $where => $n) {
            if (!in_array($where, $allowed, true)) { $this->assertSame(0, $n, "nothing in $where is left for the anonymised account"); }
        }
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM note_links WHERE note_id NOT IN (SELECT id FROM notes)'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ?', [$id]));
        $this->assertTrue($this->pointingAt($id)['quizzes.created_by'] > 0, 'this is the anonymising path');

        // Every column of users, each one checked: nothing that identifies the person is left.
        $row = $this->db->one('SELECT * FROM users WHERE id = ?', [$id]);
        $this->assertSame(['id', 'analytics_id', 'email', 'password_hash', 'display_name', 'avatar_ref', 'role', 'account_status', 'created_at', 'updated_at', 'last_login_at'], array_keys($row),
            'users has a new column: decide whether deleting must clear it, then update UserDeletion and this test');
        $this->assertSame(DeletedAccount::emailFor($id), $row['email']);
        $this->assertSame(PersonName::DELETED, $row['display_name']);
        $this->assertSame(DeletedAccount::PASSWORD_HASH, $row['password_hash']);
        $this->assertNull($row['avatar_ref']);
        $this->assertNull($row['last_login_at']);
        $this->assertTrue($row['analytics_id'] !== $before['analytics_id'], 'a new analytics id');
        $this->assertSame(['student', 'disabled'], [$row['role'], $row['account_status']]);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM sessions WHERE user_id = ?', [$id]), 'no session at all, so none is live');

        // Invisible where people are shown.
        $this->assertSame(401, $cr->get('/api/auth/me')->status);
        $this->assertSame(404, $other->get("/api/creators/$id")->status, 'no creator card');
        foreach (['/api/leaderboard?period=all', '/api/leaderboard/creators'] as $path) { $this->assertNotContains($id, $other->get($path)->body, $path); }
        $this->assertNotContains($id, $adm->get('/api/admin/users?pageSize=100')->body);
        $this->assertSame(404, $adm->get("/api/admin/users/$id")->status);
        foreach (array_keys(DatasetExporter::COLUMNS) as $ds) {
            $r = $adm->get("/api/admin/export/$ds?" . self::WINDOW . '&format=json');
            if ($r->status === 409) { continue; }
            $this->assertNotContains($before['analytics_id'], $r->contents(), "export $ds: the old analytics id is gone");
            $this->assertNotContains((string) $row['analytics_id'], $r->contents(), "export $ds: the new analytics id is not exported either");
        }
    }

    public function testDeletingWorksBeforeMigration010IsListed(): void
    {
        $row = $this->db->one('SELECT name, checksum, applied_at FROM schema_migrations WHERE name = ?', [AnswerHistory::MIGRATION]);
        $this->assertTrue($row !== null, '010 is applied in the test database');
        $this->db->exec('DELETE FROM schema_migrations WHERE name = ?', [AnswerHistory::MIGRATION]);
        $this->db->exec('RENAME TABLE answer_saves TO answer_saves_hidden');   // as on a host without 010: any statement that touches answer_saves now fails
        try {
            $this->boot();
            $this->freezeAt('2026-05-10 10:00:00');
            $adm = $this->admin(); $quiz = $this->publishQuiz($adm);
            $busy = $this->student('busy@example.test', 'Busy Student'); $idle = $this->student('idle@example.test', 'Idle Student');
            $busyId = $this->userId('busy@example.test');
            $this->takeQuiz($busy, $quiz, true);
            $this->json($busy->post('/api/workspace/tasks', ['title' => 'task']), 201);
            $this->assertTrue($this->count('SELECT COUNT(*) FROM quiz_answers WHERE attempt_id IN (SELECT id FROM quiz_attempts WHERE user_id = ?)', [$busyId]) > 0);

            $this->assertSame(204, $this->remove($adm, $this->userId('idle@example.test'), 'idle@example.test')->status, 'an account with no activity');
            $this->assertSame(204, $this->remove($adm, $busyId, 'busy@example.test')->status, 'an account with attempts and answers');
            $this->assertSame(0, $this->count('SELECT COUNT(*) FROM users WHERE id = ?', [$busyId]));
            $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_answers WHERE attempt_id NOT IN (SELECT id FROM quiz_attempts)'));
            $this->assertSame(2, $this->count("SELECT COUNT(*) FROM audit_log WHERE action = 'user.deleted'"), 'both deletions are audited');
        } finally {
            $this->db->exec('RENAME TABLE answer_saves_hidden TO answer_saves');
            $this->db->exec('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?,?,?)', [$row['name'], $row['checksum'], $row['applied_at']]);
        }
    }
}
