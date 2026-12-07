<?php
declare(strict_types=1);

namespace AryaHub\Database;

/**
 * Thin mysqli wrapper (mysqli is the driver confirmed on the host).
 *  - lazy: no connection until the first query, so static pages and /setup diagnostics work with a broken DB config
 *  - never persistent connections (shared hosts cap concurrent connections per account)
 *  - prepared statements only; strict SQL mode; utf8mb4; session time zone UTC
 */
final class Database
{
    private const SQL_MODE = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    private ?\mysqli $m = null;
    private int $depth = 0;

    /** @param array<string, mixed> $cfg host, user, pass, name, port?, socket? */
    public function __construct(private readonly array $cfg) {}

    private function conn(): \mysqli
    {
        if ($this->m !== null) {
            return $this->m;
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $m = mysqli_init();
            $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
            $m->real_connect((string) $this->cfg['host'], (string) $this->cfg['user'], (string) $this->cfg['pass'], (string) $this->cfg['name'], (int) ($this->cfg['port'] ?? 3306), $this->cfg['socket'] ?? null);
            $m->set_charset('utf8mb4');
            $m->query("SET SESSION sql_mode = '" . self::SQL_MODE . "', time_zone = '+00:00', collation_connection = 'utf8mb4_unicode_ci'");
        } catch (\mysqli_sql_exception $e) {
            throw new DatabaseException('Database connection failed: ' . $e->getMessage(), $e->getCode(), $e);
        }
        return $this->m = $m;
    }

    /** @param array<int, mixed> $params */
    private function run(string $sql, array $params): \mysqli_stmt
    {
        $conn = $this->conn();
        try {
            $stmt = $conn->prepare($sql);
            if ($params !== []) {
                $types = '';
                $vals = [];
                foreach ($params as $p) {
                    if (is_bool($p)) { $p = (int) $p; }
                    if (!is_scalar($p) && $p !== null) { throw new \InvalidArgumentException('Query parameters must be scalar or null.'); }
                    $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
                    $vals[] = $p;
                }
                $stmt->bind_param($types, ...$vals);
            }
            $stmt->execute();
            return $stmt;
        } catch (\mysqli_sql_exception $e) {
            throw new DatabaseException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /** @param array<int, mixed> $params @return array<int, array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->run($sql, $params);
        $res = $stmt->get_result();
        $rows = $res === false ? [] : $res->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /** @param array<int, mixed> $params @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array { return $this->all($sql, $params)[0] ?? null; }

    /** @param array<int, mixed> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->one($sql, $params);
        return $row === null ? null : array_values($row)[0];
    }

    /** @param array<int, mixed> $params @return int affected rows */
    public function exec(string $sql, array $params = []): int
    {
        $stmt = $this->run($sql, $params);
        $n = $stmt->affected_rows;
        $stmt->close();
        return $n;
    }

    /** Parameterless SQL: DDL for migrations and session setup only. Never put user input here. */
    public function raw(string $sql): void
    {
        try {
            $this->conn()->query($sql);
        } catch (\mysqli_sql_exception $e) {
            throw new DatabaseException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Runs $fn atomically; any Throwable rolls back and is rethrown. Nested calls use SAVEPOINTs, so an inner failure
     * that the caller catches rolls back only the inner work. DDL commits implicitly in MariaDB: never use for migrations.
     * @template T
     * @param callable(): T $fn @return T
     */
    public function transaction(callable $fn): mixed
    {
        $conn = $this->conn();
        if ($this->depth > 0) {
            $sp = 'sp_' . $this->depth;
            $conn->query("SAVEPOINT $sp");
            $this->depth++;
            try {
                $r = $fn();
                $conn->query("RELEASE SAVEPOINT $sp");
                return $r;
            } catch (\Throwable $e) {
                $conn->query("ROLLBACK TO SAVEPOINT $sp");
                throw $e;
            } finally {
                $this->depth--;
            }
        }
        $conn->begin_transaction();
        $this->depth = 1;
        try {
            $r = $fn();
            $conn->commit();
            return $r;
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        } finally {
            $this->depth = 0;
        }
    }

    /** Parameterless SELECT read row by row, without holding the whole result in memory (backups). @return \Generator<int, array<int, mixed>> */
    public function stream(string $sql): \Generator
    {
        try {
            $res = $this->conn()->query($sql, MYSQLI_USE_RESULT);
            try {
                while (($row = $res->fetch_row()) !== null) { yield $row; }
            } finally {
                $res->free();
            }
        } catch (\mysqli_sql_exception $e) {
            throw new DatabaseException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /** A value as an SQL literal for a dump file. Queries still use parameters. */
    public function literal(mixed $v): string
    {
        return $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : "'" . $this->conn()->real_escape_string((string) $v) . "'");
    }

    public function inTransaction(): bool { return $this->depth > 0; }

    public function serverVersion(): string { return $this->conn()->server_info; }

    public function close(): void
    {
        $this->m?->close();
        $this->m = null;
    }
}
