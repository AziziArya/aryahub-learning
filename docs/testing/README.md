# Testing

Zero dependencies: plain PHP 8.2+ and a MariaDB server you can create databases on. `bash tests/sandbox-setup.sh` prepares a fresh Debian/Ubuntu sandbox and prints the variables below.

```bash
# two EMPTY databases whose names contain "test" (the suite DROPS every table in them)
export TEST_DB_HOST=127.0.0.1 TEST_DB_NAME=myapp_test TEST_SCRATCH_DB=myapp_scratch_test TEST_DB_USER=... TEST_DB_PASS=...
php tests/run.php            # all
php tests/run.php Security   # one suite (substring match)
```
The runner refuses to start if a database name lacks "test" or equals the protected `aryahubi_comments`.
PHP warnings, notices **and deprecations** are turned into failures, so anything PHP 8.4 would flag fails here too.

| Suite | Tests | Covers |
|---|---|---|
| MigrationTest | 9 | apply to empty DB, idempotency, checksum tamper detection, failed migration not recorded, statement splitter, numbering, dump content, **dump imported with the mariadb client is recognised by the runner**, committed dump not stale |
| SchemaTest | 17 | InnoDB/utf8mb4, FKs, UUID/ENUM strictness, Persian/emoji, case-insensitive email, ms precision, immutable published quiz versions (triggers), one open attempt, submitted-needs-score, unique answers, history protection vs cascade, one live focus session, XP idempotency, rating rules |
| DatabaseTest | 13 | connect, lazy failure wrapping, UTC/strict/utf8mb4, param types/null, injection payloads, transactions + savepoints, errno mapping |
| ValidatorTest | 8 | unknown-field rejection, types/lengths/formats, multibyte, null |
| HttpTest | 18 | JSON/form parsing, responses, redirects (no open redirect), router 404/405, **default-deny**, admin role, error shapes (JSON vs HTML), no leaks on 500, security headers, HSTS, CSRF origin + token, rate limiting + Retry-After, no raw IPs, public-route allowlist, HEAD |
| SecurityTest | 12 | config rules, protected DB, example config inert, no committed credentials, CSRF tokens, cookies, view escaping, template traversal, entropy/ids, rate-limit windows + purge |
| AuthTest | 19 | registration/invite/mass-assignment, login indistinguishability, logout replay, throttle, roles from DB, audited admin actions, device policy, session ownership, idle/absolute expiry, CSRF origin, auth analytics events, password reset (generic, single-use, expiry), change password, profile, rate limiting, Argon2/bcrypt hashing, first-admin setup |
| QuizLogicTest | 11 | quiz definition validator (per-path issues, all four question types, limits, ids), normaliser idempotence, scorer (all-or-nothing, exact-set multiple choice, foreign options, short-answer normalisation incl. Persian) |
| QuizEngineTest | 26 | full student journey, server-side scoring, no answer key before submit, resume, injection attempts, idempotent submit, ownership/IDOR, attempt limits, timer + grace + auto-finalise + cron sweep, answer reveal setting, shuffle, visibility, version immutability, validation/preview/export-import, admin-only, events once, submit listeners |
| AcademicTest | 17 | visibility (draft/archived/group, removed membership), filters, pagination, derived states with a frozen clock, event idempotency, exam windows, escaped search, atomic link replacement, 401/403 matrix, hostile URLs, null-vs-absent, 400-not-500, 409 duplicates, dashboard, audit |
| RateLimitTest | 7 | 15 students behind one NAT address, per-user limits, anonymous per-IP limits, IP-wide ceiling, autosave bucket, resource search limit, no IP/user id in buckets |
| SetupTest | 8 | invisible when disabled, preflight, wrong token, migrate + repeat, throttle, foreign-table refusal, no credential leak, MariaDB version rule |

**Total: 165 tests, all passing** (PHP 8.3.6 + MariaDB 10.11.14). The sandbox MariaDB can stop between tool calls: re-run `bash tests/sandbox-setup.sh` and re-export the variables before `php tests/run.php`.

## Also verified manually in Stage 2 (not part of the suite)
- Simulated shared host whose DB user lacks the TRIGGER privilege: 6 migrations apply, `integrity_triggers` = unavailable with the real reason, retried each run.
- Real HTTP through `public/index.php` with `php -S`: pages, JSON, HEAD, headers, `/setup` flow, cross-origin refusal, 503 on missing config.
- Mutation checks: disabling default-deny, admin check, failed-migration recording, escaping, unknown-field rejection, origin check, protected-DB guard, rollback, and collision guard each makes a test fail.

## Not covered / not possible here
PHP 8.4 and MariaDB 11.4 (sandbox has 8.3.6 / 10.11.14), Apache `.htaccess` behaviour (LiteSpeed/Apache on cPanel), real `mail()`, browsers.
