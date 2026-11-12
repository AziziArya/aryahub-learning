<?php
declare(strict_types=1);

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;

/** Integrity rules carried over from the SQLite prototype (platform.txt s.149-157), proven on real MariaDB. */
final class SchemaTest extends TestCase
{
    private Database $db;
    private string $now;

    public function setUp(): void
    {
        $this->db = Env::db();
        Env::truncateData($this->db);
        $this->now = Clock::db();
    }

    private function user(?string $email = null): string
    {
        $id = Ids::uuidv7();
        $this->db->exec('INSERT INTO users (id, analytics_id, email, password_hash, display_name, created_at, updated_at) VALUES (?,?,?,?,?,?,?)', [$id, Ids::uuidv7(), $email ?? "$id@x.test", 'h', 'U', $this->now, $this->now]);
        return $id;
    }

    /** @return array{user: string, quiz: string, version: string, question: string, option: string} */
    private function quiz(): array
    {
        $u = $this->user();
        $q = Ids::uuidv7(); $v = Ids::uuidv7(); $qq = Ids::uuidv7(); $o = Ids::uuidv7();
        $this->db->exec("INSERT INTO quizzes (id, title, created_by, quiz_type, created_at, updated_at) VALUES (?,?,?,'official',?,?)", [$q, 'Q', $u, $this->now, $this->now]);
        $this->db->exec('INSERT INTO quiz_versions (id, quiz_id, version_number, title, created_by, created_at) VALUES (?,?,?,?,?,?)', [$v, $q, 1, 'Q', $u, $this->now]);
        $this->db->exec("INSERT INTO questions (id, quiz_version_id, question_type, prompt, position) VALUES (?,?,'single_choice','2+2?',0)", [$qq, $v]);
        $this->db->exec('INSERT INTO question_options (id, question_id, option_text, position, is_correct) VALUES (?,?,?,?,1)', [$o, $qq, '4', 0]);
        return ['user' => $u, 'quiz' => $q, 'version' => $v, 'question' => $qq, 'option' => $o];
    }

    private function publish(string $versionId): void { $this->db->exec('UPDATE quiz_versions SET published_at = ? WHERE id = ?', [$this->now, $versionId]); }

    private function sqlFails(string $sql, array $p, string $contains, ?int $errno = null): void
    {
        $e = $this->assertThrows(DatabaseException::class, fn() => $this->db->exec($sql, $p), $contains);
        if ($errno !== null) { $this->assertSame($errno, $e->errno); }
    }

    private function triggers(): bool
    {
        return $this->db->value("SELECT status FROM schema_features WHERE name = 'integrity_triggers'") === 'enabled';
    }

    public function testEveryTableIsInnoDbUtf8mb4WithExplicitCollation(): void
    {
        $bad = $this->db->all("SELECT table_name t, engine e, table_collation c FROM information_schema.tables WHERE table_schema = DATABASE() AND (engine <> 'InnoDB' OR table_collation <> 'utf8mb4_unicode_ci')");
        $this->assertSame([], $bad, 'all tables must be InnoDB + utf8mb4_unicode_ci (MariaDB 11.4 changed the default, so never rely on it)');
    }

    public function testForeignKeysAreEnforced(): void
    {
        $this->sqlFails('INSERT INTO sessions (id, user_id, device_id, token_hash, created_at, last_seen_at, expires_at) VALUES (?,?,?,?,?,?,?)', [Ids::uuidv7(), Ids::uuidv7(), Ids::uuidv7(), str_repeat('a', 64), $this->now, $this->now, $this->now], 'foreign key', 1452);
    }

    public function testEveryRelationshipHasAForeignKey(): void
    {
        $n = (int) $this->db->value("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()");
        $this->assertTrue($n >= 70, "expected the full relational web, found only $n foreign keys");
    }

    public function testInvalidUuidAndInvalidEnumAreRejectedNotCoerced(): void
    {
        $this->sqlFails('INSERT INTO users (id, analytics_id, email, password_hash, display_name, created_at, updated_at) VALUES (?,?,?,?,?,?,?)', ['not-a-uuid', Ids::uuidv7(), 'a@x.test', 'h', 'U', $this->now, $this->now], '');
        $this->sqlFails("INSERT INTO users (id, analytics_id, email, password_hash, display_name, role, created_at, updated_at) VALUES (?,?,?,?,?,'superadmin',?,?)", [Ids::uuidv7(), Ids::uuidv7(), 'b@x.test', 'h', 'U', $this->now, $this->now], '');
    }

    public function testUnicodeSurvivesIncludingPersianAndEmoji(): void
    {
        $id = $this->user('uni@x.test');
        $name = 'آریا 🎓 Zoë';
        $this->db->exec('UPDATE users SET display_name = ? WHERE id = ?', [$name, $id]);
        $this->assertSame($name, $this->db->value('SELECT display_name FROM users WHERE id = ?', [$id]));
    }

    public function testEmailUniquenessIsCaseInsensitive(): void
    {
        $this->user('Same@x.test');
        $this->sqlFails('INSERT INTO users (id, analytics_id, email, password_hash, display_name, created_at, updated_at) VALUES (?,?,?,?,?,?,?)', [Ids::uuidv7(), Ids::uuidv7(), 'same@X.TEST', 'h', 'U', $this->now, $this->now], '', 1062);
    }

    public function testTimestampsKeepMillisecondPrecision(): void
    {
        $id = $this->user();
        $this->db->exec('UPDATE users SET last_login_at = ? WHERE id = ?', ['2026-01-02 03:04:05.678', $id]);
        $this->assertSame('2026-01-02 03:04:05.678', $this->db->value('SELECT last_login_at FROM users WHERE id = ?', [$id]));
    }

    public function testPublishedQuizVersionsAreImmutable(): void
    {
        if (!$this->triggers()) { $this->skip('integrity triggers unavailable on this server (application guard arrives with the quiz module)'); }
        $f = $this->quiz();
        $this->db->exec("UPDATE questions SET prompt = '2+2 = ?' WHERE id = ?", [$f['question']]);   // draft: allowed
        $this->publish($f['version']);
        $this->sqlFails('UPDATE questions SET prompt = ? WHERE id = ?', ['changed', $f['question']], 'immutable');
        $this->sqlFails('UPDATE question_options SET is_correct = 0 WHERE id = ?', [$f['option']], 'immutable');
        $this->sqlFails('DELETE FROM question_options WHERE id = ?', [$f['option']], 'immutable');
        $this->sqlFails("INSERT INTO questions (id, quiz_version_id, question_type, prompt, position) VALUES (?,?,'true_false','x',1)", [Ids::uuidv7(), $f['version']], 'immutable');
        $this->sqlFails('UPDATE quiz_versions SET title = ? WHERE id = ?', ['x', $f['version']], 'immutable');
        $this->sqlFails('DELETE FROM quiz_versions WHERE id = ?', [$f['version']], 'immutable');
    }

    public function testOnlyOneOpenAttemptPerUserAndVersion(): void
    {
        $f = $this->quiz();
        $ins = fn(string $id) => $this->db->exec('INSERT INTO quiz_attempts (id, quiz_version_id, user_id, started_at) VALUES (?,?,?,?)', [$id, $f['version'], $f['user'], $this->now]);
        $a1 = Ids::uuidv7();
        $ins($a1);
        $e = $this->assertThrows(DatabaseException::class, fn() => $ins(Ids::uuidv7()));
        $this->assertSame(1062, $e->errno, 'second open attempt must hit the UNIQUE key');
        $this->db->exec("UPDATE quiz_attempts SET status = 'abandoned' WHERE id = ?", [$a1]);
        $ins(Ids::uuidv7());                       // allowed once the first is closed
        $this->db->exec("UPDATE quiz_attempts SET status = 'abandoned' WHERE status = 'in_progress'");
        $ins(Ids::uuidv7());
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM quiz_attempts'), 'many closed attempts are fine');
    }

    public function testAnotherUserMayHaveTheirOwnOpenAttempt(): void
    {
        $f = $this->quiz();
        $other = $this->user();
        foreach ([$f['user'], $other] as $u) { $this->db->exec('INSERT INTO quiz_attempts (id, quiz_version_id, user_id, started_at) VALUES (?,?,?,?)', [Ids::uuidv7(), $f['version'], $u, $this->now]); }
        $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM quiz_attempts WHERE status = 'in_progress'"));
    }

    public function testSubmittedAttemptsMustCarryAScoreAndPercentageStaysInRange(): void
    {
        $f = $this->quiz();
        $a = Ids::uuidv7();
        $this->db->exec('INSERT INTO quiz_attempts (id, quiz_version_id, user_id, started_at) VALUES (?,?,?,?)', [$a, $f['version'], $f['user'], $this->now]);
        $this->sqlFails("UPDATE quiz_attempts SET status = 'submitted' WHERE id = ?", [$a], 'chk_attempt_submitted');
        $this->sqlFails("UPDATE quiz_attempts SET status = 'submitted', submitted_at = ?, score = 1, percentage = 150 WHERE id = ?", [$this->now, $a], 'chk_attempt_pct');
        $this->db->exec("UPDATE quiz_attempts SET status = 'submitted', submitted_at = ?, score = 1, max_score = 1, percentage = 100 WHERE id = ?", [$this->now, $a]);
    }

    public function testQuizAnswerIsUniquePerAttemptAndQuestion(): void
    {
        $f = $this->quiz();
        $a = Ids::uuidv7();
        $this->db->exec('INSERT INTO quiz_attempts (id, quiz_version_id, user_id, started_at) VALUES (?,?,?,?)', [$a, $f['version'], $f['user'], $this->now]);
        $ins = fn() => $this->db->exec('INSERT INTO quiz_answers (id, attempt_id, question_id, selected_option_id, answered_at) VALUES (?,?,?,?,?)', [Ids::uuidv7(), $a, $f['question'], $f['option'], $this->now]);
        $ins();
        $this->assertSame(1062, $this->assertThrows(DatabaseException::class, $ins)->errno);
    }

    public function testHistoryIsProtectedFromUserDeletionButPersonalDataCascades(): void
    {
        $f = $this->quiz();
        $this->db->exec('INSERT INTO quiz_attempts (id, quiz_version_id, user_id, started_at) VALUES (?,?,?,?)', [Ids::uuidv7(), $f['version'], $f['user'], $this->now]);
        $this->sqlFails('DELETE FROM users WHERE id = ?', [$f['user']], 'foreign key', 1451);   // attempts reference the user: history survives
        $u = $this->user();
        $this->db->exec("INSERT INTO tasks (id, user_id, title, created_at, updated_at) VALUES (?,?,'t',?,?)", [Ids::uuidv7(), $u, $this->now, $this->now]);
        $this->db->exec('DELETE FROM users WHERE id = ?', [$u]);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM tasks WHERE user_id = ?', [$u]), 'private tasks go with the user');
    }

    public function testOnlyOneLiveFocusSessionAndTaskCompletionRule(): void
    {
        $u = $this->user();
        $ins = fn() => $this->db->exec("INSERT INTO focus_sessions (id, user_id, timer_type, planned_seconds, started_at, created_at) VALUES (?,?,'focus_25',1500,?,?)", [Ids::uuidv7(), $u, $this->now, $this->now]);
        $ins();
        $this->assertSame(1062, $this->assertThrows(DatabaseException::class, $ins)->errno);
        $this->sqlFails("INSERT INTO tasks (id, user_id, title, status, created_at, updated_at) VALUES (?,?,'x','completed',?,?)", [Ids::uuidv7(), $u, $this->now, $this->now], 'chk_task_completed');
        $this->sqlFails("INSERT INTO focus_sessions (id, user_id, timer_type, status, planned_seconds, started_at, created_at) VALUES (?,?,'custom','completed',60,?,?)", [Ids::uuidv7(), $u, $this->now, $this->now], 'chk_focus_ended');
    }

    public function testXpLedgerIsIdempotentAndAnalyticsKeysAllowManyNulls(): void
    {
        $u = $this->user();
        $xp = fn() => $this->db->exec("INSERT INTO xp_events (id, user_id, amount, source_type, reason, idempotency_key, created_at) VALUES (?,?,10,'quiz_attempt','quiz_completed','k1',?)", [Ids::uuidv7(), $u, $this->now]);
        $xp();
        $this->assertSame(1062, $this->assertThrows(DatabaseException::class, $xp)->errno, 'a retried award cannot double-pay');
        $this->sqlFails("INSERT INTO xp_events (id, user_id, amount, source_type, reason, idempotency_key, created_at) VALUES (?,?,0,'x','x','k2',?)", [Ids::uuidv7(), $u, $this->now], 'chk_xp_amount');
        $ev = fn(?string $key) => $this->db->exec("INSERT INTO analytics_events (id, user_id, event_name, occurred_at, idempotency_key) VALUES (?,?,'login_completed',?,?)", [Ids::uuidv7(), $u, $this->now, $key]);
        $ev(null); $ev(null); $ev('e1');
        $this->assertSame(1062, $this->assertThrows(DatabaseException::class, fn() => $ev('e1'))->errno);
        $this->assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM analytics_events'));
    }

    public function testRatingRangeAndUniquenessPerUser(): void
    {
        $f = $this->quiz();
        $ins = fn(int $r) => $this->db->exec('INSERT INTO quiz_ratings (id, quiz_id, user_id, rating, created_at, updated_at) VALUES (?,?,?,?,?,?)', [Ids::uuidv7(), $f['quiz'], $f['user'], $r, $this->now, $this->now]);
        $this->assertThrows(DatabaseException::class, fn() => $ins(6), 'chk_rating');
        $ins(5);
        $this->assertSame(1062, $this->assertThrows(DatabaseException::class, fn() => $ins(4))->errno);
    }

    public function testRateLimitTableExists(): void
    {
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'rate_limits'"));
    }
}
