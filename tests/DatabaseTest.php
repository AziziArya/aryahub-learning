<?php
declare(strict_types=1);

use AryaHub\Database\Database;
use AryaHub\Database\DatabaseException;

final class DatabaseTest extends TestCase
{
    private Database $db;

    public function setUp(): void
    {
        $this->db = Env::db();
        $this->db->raw('DROP TABLE IF EXISTS t_scratch');
        $this->db->raw('CREATE TABLE t_scratch (id INT PRIMARY KEY, name VARCHAR(100) NULL, amount DECIMAL(8,2) NULL, ratio DOUBLE NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function tearDown(): void { $this->db->raw('DROP TABLE IF EXISTS t_scratch'); }

    public function testConnectionAndServerVersion(): void
    {
        $this->assertSame(1, (int) $this->db->value('SELECT 1'));
        $this->assertContains('MariaDB', $this->db->serverVersion());
    }

    public function testConnectionIsLazyAndFailuresAreWrapped(): void
    {
        $bad = new Database(['host' => Env::get('TEST_DB_HOST'), 'port' => (int) (getenv('TEST_DB_PORT') ?: 3306), 'name' => 'nope_test', 'user' => 'nobody', 'pass' => 'wrong']);   // constructing must not connect
        $e = $this->assertThrows(DatabaseException::class, fn() => $bad->value('SELECT 1'));
        $this->assertTrue(in_array($e->errno, [1045, 1044, 1049, 1698], true), 'got errno ' . $e->errno);
    }

    public function testSessionIsUtcStrictAndUtf8mb4(): void
    {
        $this->assertSame('+00:00', $this->db->value('SELECT @@session.time_zone'));
        $this->assertContains('STRICT_ALL_TABLES', (string) $this->db->value('SELECT @@session.sql_mode'));
        $this->assertSame('utf8mb4', $this->db->value('SELECT @@character_set_client'));
    }

    public function testParameterTypesNullAndRoundTrip(): void
    {
        $this->db->exec('INSERT INTO t_scratch (id, name, amount, ratio) VALUES (?,?,?,?)', [1, 'Zoë 🎓 آریا', 12.5, 0.25]);
        $this->db->exec('INSERT INTO t_scratch (id, name, amount, ratio) VALUES (?,?,?,?)', [2, null, null, null]);
        $r = $this->db->one('SELECT * FROM t_scratch WHERE id = ?', [1]);
        $this->assertSame(1, $r['id'], 'INT comes back as int');
        $this->assertSame('Zoë 🎓 آریا', $r['name']);
        $this->assertSame('12.50', $r['amount'], 'DECIMAL stays a string: no float rounding of scores/XP');
        $this->assertSame(0.25, $r['ratio']);
        $this->assertNull($this->db->one('SELECT * FROM t_scratch WHERE id = ?', [2])['name']);
        $this->assertNull($this->db->one('SELECT * FROM t_scratch WHERE id = ?', [99]));
        $this->assertNull($this->db->value('SELECT name FROM t_scratch WHERE id = ?', [99]));
        $this->assertThrows(InvalidArgumentException::class, fn() => $this->db->all('SELECT ?', [[1, 2]]));
    }

    public function testBooleansBindAsIntegers(): void
    {
        $this->db->exec('INSERT INTO t_scratch (id, name) VALUES (?,?)', [3, 'x']);
        $this->assertSame(1, $this->db->exec('UPDATE t_scratch SET id = ? WHERE id = ?', [true, 3]));
    }

    public function testInjectionPayloadsAreStoredAsPlainData(): void
    {
        $evil = "x'); DROP TABLE t_scratch; -- \" \\ ";
        $this->db->exec('INSERT INTO t_scratch (id, name) VALUES (?,?)', [1, $evil]);
        $this->assertSame($evil, $this->db->value('SELECT name FROM t_scratch WHERE id = 1'));
        $this->assertSame(0, count($this->db->all('SELECT * FROM t_scratch WHERE name = ?', ["' OR '1'='1"])), 'a quote in a parameter cannot widen the query');
    }

    public function testExecReturnsAffectedRows(): void
    {
        $this->db->exec('INSERT INTO t_scratch (id) VALUES (1),(2),(3)');
        $this->assertSame(2, $this->db->exec('DELETE FROM t_scratch WHERE id > ?', [1]));
    }

    public function testTransactionCommitsOnSuccessAndReturnsTheValue(): void
    {
        $r = $this->db->transaction(function () { $this->db->exec('INSERT INTO t_scratch (id) VALUES (10)'); return 'done'; });
        $this->assertSame('done', $r);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM t_scratch'));
        $this->assertFalse($this->db->inTransaction());
    }

    public function testTransactionRollsBackOnAnyThrowable(): void
    {
        $this->assertThrows(RuntimeException::class, fn() => $this->db->transaction(function () { $this->db->exec('INSERT INTO t_scratch (id) VALUES (11)'); throw new RuntimeException('boom'); }), 'boom');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM t_scratch'));
        $this->assertFalse($this->db->inTransaction(), 'state is reset after a failure');
        $this->assertThrows(DatabaseException::class, fn() => $this->db->transaction(function () { $this->db->exec('INSERT INTO t_scratch (id) VALUES (12)'); $this->db->exec('INSERT INTO t_scratch (id) VALUES (12)'); }));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM t_scratch'), 'a SQL error mid-way undoes the earlier statement');
    }

    public function testNestedTransactionsUseSavepoints(): void
    {
        $this->db->transaction(function () {
            $this->db->exec('INSERT INTO t_scratch (id) VALUES (20)');
            try {
                $this->db->transaction(function () { $this->db->exec('INSERT INTO t_scratch (id) VALUES (21)'); throw new RuntimeException('inner'); });
            } catch (RuntimeException) {}
            $this->db->exec('INSERT INTO t_scratch (id) VALUES (22)');
        });
        $this->assertSame([20, 22], array_map('intval', array_column($this->db->all('SELECT id FROM t_scratch ORDER BY id'), 'id')), 'inner work rolled back, outer work kept');
    }

    public function testErrorsCarryTheMariaDbErrno(): void
    {
        $this->db->exec('INSERT INTO t_scratch (id) VALUES (1)');
        $e = $this->assertThrows(DatabaseException::class, fn() => $this->db->exec('INSERT INTO t_scratch (id) VALUES (1)'));
        $this->assertTrue($e->isDuplicateKey());
        $m = $this->assertThrows(DatabaseException::class, fn() => $this->db->all('SELECT * FROM table_that_does_not_exist'));
        $this->assertTrue($m->isMissingTable());
        $this->assertThrows(DatabaseException::class, fn() => $this->db->raw('THIS IS NOT SQL'));
    }

    public function testStrictModeRejectsOverlongAndInvalidValues(): void
    {
        $this->assertThrows(DatabaseException::class, fn() => $this->db->exec('INSERT INTO t_scratch (id, name) VALUES (?,?)', [1, str_repeat('x', 101)]), 'too long', );
    }

    public function testLikeWithEscapedWildcards(): void
    {
        $this->db->exec("INSERT INTO t_scratch (id, name) VALUES (1,'100%'),(2,'1000')");
        $like = '%' . preg_replace('/[|%_]/', '|$0', '100%') . '%';
        $this->assertSame(1, count($this->db->all("SELECT id FROM t_scratch WHERE name LIKE ? ESCAPE '|'", [$like])));
    }
}
