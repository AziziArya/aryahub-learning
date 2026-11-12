# ADR-0002: Production architecture is PHP 8.4 + MariaDB (supersedes ADR-0001)

Status: accepted. Supersedes ADR-0001 (Node + SQLite), which is kept only as history.

## Context: the real hosting constraint (from the owner's cPanel review)
Linux shared hosting, cPanel 138, domain aryahub.ir, SSL active, PHP 8.4.27 (mysqli, mysqlnd, mbstring, curl),
MariaDB 11.4.13, phpMyAdmin 5.2.3, cron available. **No Node.js manager, no SSH.** 1 GB RAM, ~1.95 GB disk, ~1.33 GB DB.
The existing database is named `aryahubi_comments`, i.e. it probably already serves something else.

## Decision
- Backend: PHP 8.4, **no Composer dependencies at runtime** (nothing can be installed without SSH; everything ships in the upload).
- Database: MariaDB via **mysqli** (the only driver the owner confirmed). JSON only for flexible payloads (quiz definition, event metadata).
- Frontend: plain HTML + CSS + JavaScript, no build step required on the server.
- Sessions: our own DB-backed sessions (not PHP file sessions). Rate limiting: DB table (no Redis). Background work: cPanel cron running `bin/cron.php`.
- No SSH means no CLI for the operator, so provisioning is a **guarded web installer** (`public/setup.php`, one-time token, self-locking) plus a
  **phpMyAdmin-importable schema dump** generated from the same migrations.
- Config is a PHP file outside the web root (`config/config.php`), because shared hosting has no reliable environment variables.

## Hosting-driven design rules
1. Project root lives **above** `public_html`; only `public/` contents go into `public_html`. `.htaccess` deny files are defence in depth.
2. MariaDB has **no transactional DDL**: a failed migration can leave partial state. The runner records a migration only after all its statements succeed and reports the failing statement.
3. MariaDB has **no partial indexes**: "one open attempt per student/quiz" and "one live focus session" use a STORED generated column that is NULL when closed, inside a UNIQUE index.
4. **Triggers may be unavailable** on shared hosts (error 1419 when binary logging is on and the user lacks SUPER). Immutable published quiz versions are therefore enforced twice:
   DB triggers (optional migration, tried on every run, status shown in the installer) **and** an application-level guard in the quiz module. The installer reports which layers are active.
5. Never install into a database that already holds other tables: the installer refuses and tells the owner to create a dedicated database (recommended: a new `aryahubi_learning`), because `aryahubi_comments` may contain unrelated data.
6. Memory budget: Argon2id at 19 MiB / 2 passes (OWASP minimum profile), bcrypt-sha256 fallback if Argon2 is missing.

## Consequences
- Anything needing a long-running process (websockets, queues) is out. Not required by the spec.
- Tested here on PHP 8.3.6 + MariaDB 10.11.14 (the newest available in the sandbox); code avoids anything 8.4 deprecates and the suite turns all PHP deprecations into failures. It has **not** been run on PHP 8.4 / MariaDB 11.4 until deployed; the installer's self-check exists to surface differences on the real host.

## Alternatives considered
Node via cPanel "Setup Node.js App": not present. Laravel: needs Composer/SSH to install and update. Static SPA + hosted backend (Supabase): moves authorization into policies I cannot test and splits the deployment.
