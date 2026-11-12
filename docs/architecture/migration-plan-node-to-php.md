> **Status:** historical. Stages 2 and 3 adopted the schema, runner, reusable core and the auth/admin/audit/analytics modules described here (see ADR-0003 and ADR-0004).

# Migration plan: Node/SQLite prototype -> PHP 8.4 / MariaDB

The Node code is kept under `reference/node-prototype/` as an executable specification (its 21 tests describe the required behaviour). It is not part of the deployment.

## What carries over, and how

| Component | Reuse | Notes |
|---|---|---|
| Entity model & relationships | Conceptually 100% | Same tables, same FKs. `groups` renamed `user_groups` (avoid a keyword that is reserved in some MySQL-family versions). |
| Migrations | Translated by hand, not copied | See translation table. Same numbering, same checksum rule. |
| Auth rules (invite, password policy, indistinguishable login failures, per-account throttle, generic reset response, single-use reset token, mass-assignment rejection) | 100% behaviour | Re-implemented in PHP; each rule has a ported test. |
| Session logic (opaque token, hash stored, sliding idle + absolute max, revoke on suspend/password change) | 100% | Own DB sessions instead of PHP sessions. |
| Device policy (cookie-identified, 2 normal, 3rd flagged, admin revoke only blocks) | 100% | Unchanged; UA parsing ported. |
| Authorization (server-side, role read from DB every request) | 100% + stronger | Routes now **default to requiring auth**; public routes must opt out explicitly. A test enumerates every route. |
| Audit log / security events | 100% | |
| Analytics event model + closed taxonomy | 100% | |
| Quiz versioning + immutability | Concept 100%, enforcement changes | Triggers may be unavailable on shared hosting -> app-level guard added (ADR-0002 rule 4). |
| XP idempotency | 100% | UNIQUE idempotency_key kept; `INSERT ... ON DUPLICATE KEY UPDATE`. |
| Tests | Behaviour ported | Own zero-dependency PHP runner, real MariaDB. |
| Docs/ADRs | Kept; ADR-0001 superseded | |
| Node-specific (Fastify, zod, better-sqlite3, node:test, `.npmrc`) | Dropped | |

## SQLite -> MariaDB translation table

| SQLite prototype | MariaDB |
|---|---|
| `TEXT PRIMARY KEY` ids (UUIDv7 strings) | native `UUID` type (16 bytes, string interface, FK-able, v7 stays time-ordered) |
| ISO text timestamps | `DATETIME(3)`, always UTC (`time_zone='+00:00'` on every connection); not `TIMESTAMP` (2038, implicit updates) |
| `CHECK (col IN (...))` enums | `ENUM(...)` with strict `sql_mode` (bad values error instead of becoming `''`) |
| `json_valid` CHECK | `JSON` (MariaDB alias for LONGTEXT + JSON_VALID check) |
| Partial unique indexes (`WHERE status='in_progress'`) | STORED generated column (1 when open, NULL otherwise) in a UNIQUE index |
| `BEFORE ... WHEN` triggers using `RAISE(ABORT)` | `SIGNAL SQLSTATE '45000'` triggers, in an *optional* migration |
| `REAL` scores | `DECIMAL(8,2)` / `DECIMAL(5,2)` |
| `INSERT OR IGNORE` | `INSERT ... ON DUPLICATE KEY UPDATE id = id` (never `INSERT IGNORE`, which hides unrelated errors) |
| `PRAGMA foreign_keys` | InnoDB FKs always on; every table `ENGINE=InnoDB utf8mb4 utf8mb4_unicode_ci` set explicitly (MariaDB 11.4 changed the default collation, so we never rely on it) |
| in-memory SQLite for tests | a real MariaDB test database, truncated between tests |
| in-process rate limit plugin | `rate_limits` table (fixed window, hashed IP) |

## New because of shared hosting
`/setup` web migration runner, phpMyAdmin dump generator, `bin/cron.php`, `config/config.php`, NativeMailer (PHP `mail()`), table-collision preflight.

## Order of work (this milestone -> next)
1 plan/ADR (this) -> 2 foundation (config, DB, HTTP kernel, validator) -> 3 migrations + integrity tests -> 4 auth/session/device/audit/analytics/admin -> 5 installer + cron + dump -> 6 tests green -> then design direction, academic content, quiz engine, ...
