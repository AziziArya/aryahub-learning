# ADR-0003: Stage 2 foundation design decisions

Status: accepted (Stage 2). Builds on ADR-0002.

| # | Decision | Reason |
|---|---|---|
| 1 | **mysqli**, wrapped in `Database\Database`; **lazy connection**; no persistent connections | mysqli is what the host confirmed; lazy connect lets `/setup` diagnose a bad DB config instead of dying at bootstrap; shared hosts cap connections per account |
| 2 | Every DB failure is a `DatabaseException` with the MariaDB errno; the Kernel never shows its message | no SQL/paths/credentials leak; code can branch on errno (duplicate key, missing table) |
| 3 | Strict SQL mode, utf8mb4, session time zone UTC on every connection; every table declares InnoDB + `utf8mb4_unicode_ci` | MariaDB 11.4 changed the default collation; never rely on server defaults |
| 4 | Nested transactions use **SAVEPOINT**s | an inner failure that the caller catches must not leave half-written data |
| 5 | **Default-deny routing**: routes need a session unless `auth => 'none'`; `admin` is enforced in the Kernel; a test pins the list of public routes (`App::PUBLIC_ROUTES`) | a forgotten option can never expose a route |
| 6 | Authentication is a seam (`SessionResolver` -> `Principal`); Stage 2 ships only `NullSessionResolver` | keeps Stage 3 scope separate; until then every protected route answers 401 |
| 7 | CSRF: SameSite=Lax cookies + Origin/`Sec-Fetch-Site` check on unsafe methods + optional signed stateless token (`csrf => true`, bound to the session id in Stage 3) | defence in depth; works without server-side token storage |
| 8 | Cookies: `__Host-` prefix, Secure, HttpOnly, SameSite=Lax in production (`Security\Cookies`) | one place decides attributes |
| 9 | Rate limiting in table `rate_limits`, bucket = HMAC(rule + IP); fails open only when the table does not exist yet (before first migration) | no Redis; raw IPs never stored |
| 10 | JSON bodies require `application/json` (415 otherwise); unknown JSON fields are rejected (`Validator`) | cross-site HTML forms cannot send JSON; blocks mass assignment (`role`, `xp`, `score`) |
| 11 | HTML via `View`: templates get `$e()` (escape) and `$v`; template names are whitelisted; CSP has no `unsafe-inline` | XSS-safe by construction; no inline scripts/styles allowed |
| 12 | Migrations: statements split on a `-- @@` line (trigger bodies contain `;`), `{{T}}` = table options, checksum stored, edit-after-apply refused, recorded only after full success | MariaDB has no transactional DDL |
| 13 | `*.optional.sql` migrations (triggers) are best-effort and retried every run; status in `schema_features` | hosts may refuse the TRIGGER privilege (verified by simulation) |
| 14 | `/setup` page = web migration runner, disabled unless `setup_token` is set, constant-time token compare, file-based failed-attempt throttle, refuses a database holding unrelated tables | no SSH; the owner's `aryahubi_comments` must never be touched |
| 15 | `Config` hard-refuses database name `aryahubi_comments`, https/secret/placeholder problems in production | fail closed at startup |
| 16 | Config is `config/config.php` outside the web root, never committed; `config.example.php` cannot start in production (CHANGE_ME rejected) | shared hosting has no dependable env vars |
| 17 | No Composer, no third-party PHP code at runtime; own PSR-4 autoloader; zero-dependency test runner | nothing can be installed without SSH; everything ships in the upload |
| 18 | `database/dist/aryahub-schema.sql` is generated from the migrations and a test fails if it is stale | phpMyAdmin import path cannot drift |
