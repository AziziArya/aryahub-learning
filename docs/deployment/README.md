# Deploying to cPanel shared hosting (PHP 8.4 + MariaDB)

State after Wave 1: the backend (auth, academic content, quiz engine, admin API) can be deployed; the student/admin UI arrives in Wave 3, so until then the app is API-only.
**Nothing below has been tested on the real cPanel host yet.** It was verified on PHP 8.3.6 + MariaDB 10.11.14 in a sandbox; see "What to check first".

## Prerequisites
- cPanel with PHP 8.4 selected (cPanel > **Select PHP Version**): extensions `mysqli`, `mbstring`, `json` enabled (curl is not needed yet).
- MariaDB 10.7 or newer (you have 11.4.13). HTTPS active (you have SSL).
- **A new, empty database** (cPanel > **MySQL Databases**): create database (e.g. `aryahubi_learning`), create a user, add the user to the database with **ALL PRIVILEGES**.
  Do **not** use `aryahubi_comments`: the application refuses to start with that name, and `/setup` refuses any database that already contains other tables.

## Wave 1 additions (read before step 2)
Optional key `rate_limit_ip_unsafe_per_min` (default 3000): IP-wide ceiling for state-changing requests. Keep it high, a whole class may share one address. Run `/setup` again after upgrading: migration `008_attempt_timed_out` is applied by the same runner (phpMyAdmin users: re-import is NOT needed on an existing database, run `/setup`; fresh installs can import `database/dist/aryahub-schema.sql`).
`config/config.example.php` now also contains: `registration_invite_code` (give this code to your class; registration needs it), `default_group_name`, `max_recognized_devices`, `session_idle_days`/`session_max_days`, `password` (Argon2id settings), and `mail` (`driver` = `mail` uses PHP mail() via cPanel; set SPF/DKIM for aryahub.ir for deliverability). After running migrations on `/setup`, the same page shows a **First administrator** form (needs the setup token); alternatively run `ADMIN_PASSWORD=... php bin/create-admin.php email "Name"` where a terminal exists. Cron `bin/cron.php` now also expires old sessions and auto-submits timed-out quiz attempts. *(Verification checklist and cPanel steps below were written for the foundation and still apply; real-host testing has not happened yet.)*

## 1. Upload (File Manager or FTP)
Project root goes **above** `public_html` so config and source are unreachable from the web:

```
/home/USER/aryahub/          <- upload: app/  bin/  config/  database/  storage/  templates/
/home/USER/public_html/      <- upload the CONTENTS of public/:  index.php  .htaccess  assets/
```
Do not upload `tests/`, `docs/`, `reference/` (harmless, just unnecessary).
Because `public_html` is not inside the project folder, create the file `public_html/root.php` containing exactly:
```php
<?php return '/home/USER/aryahub';
```
(replace USER with your cPanel username; `.htaccess` already blocks direct access to `root.php`).

## 2. Configure
1. In `/home/USER/aryahub/config/` copy `config.example.php` to `config.php` (File Manager > Copy) and edit it.
2. Fill in `db.name`, `db.user`, `db.pass` (the NEW database), `app_url` = `https://aryahub.ir`.
3. `app_secret`: 64 random hex characters (https://www.random.org/strings/ or any password generator, 32+ characters minimum).
4. `setup_token`: a random 24+ character string. It enables the `/setup` page.
5. Permissions (File Manager > Permissions): `config/config.php` = **640** (or 600), `storage/` and its subfolders = **750** (755 if the web server user differs from the owner and logging fails).
Never put secrets anywhere else, and never commit `config.php`.

## 3. Create the tables: choose ONE way
**A. Web setup (recommended).** Open `https://aryahub.ir/setup`. It runs pre-flight checks (PHP, extensions, database connection, MariaDB version, empty database, writable storage). If all pass, enter the setup token and press *Run migrations*. Safe to repeat.
**B. phpMyAdmin import.** Select the new (empty) database > **Import** > choose `database/dist/aryahub-schema.sql` > Go. If the very last section (triggers) fails with a privilege error, the tables are already complete: the application records that triggers are unavailable and uses its own guard (see ADR-0002 rule 4). Afterwards `/setup` will show every migration as applied.

## 4. Lock it down
Edit `config.php`: set `'setup_token' => ''` and save. `/setup` then answers 404 like any unknown page.

## 5. Cron (optional now, used by later stages)
cPanel > **Cron Jobs**, hourly:
`/usr/local/bin/php /home/USER/aryahub/bin/cron.php >/dev/null 2>&1`
(cPanel's Cron page shows the correct PHP path for your account; on EasyApache it is often `/opt/cpanel/ea-php84/root/usr/bin/php`.) It currently purges old rate-limit counters.

## 6. Verification checklist
- [ ] `https://aryahub.ir/api/health` returns `{"status":"ok"}`
- [ ] `https://aryahub.ir/` shows the foundation page; `http://` redirects to `https://` (cPanel "Force HTTPS Redirect", or uncomment the block in `.htaccess`)
- [ ] `https://aryahub.ir/setup` is 404 after step 4
- [ ] `https://aryahub.ir/config/config.php`, `/app/`, `/storage/` are NOT reachable (404/403)
- [ ] Response headers include `Strict-Transport-Security`, `X-Frame-Options: DENY`, `Content-Security-Policy`
- [ ] A made-up URL shows the styled 404 page; `/api/nothing` returns JSON 404
- [ ] `storage/logs/` receives a file after the first cron run
- [ ] phpMyAdmin shows 45 tables (43 domain + 2 bookkeeping); `schema_migrations` lists 7 rows (001-006, 008); `schema_features` says whether triggers are `enabled` or `unavailable`

## What to check first on the real host (unverified assumptions)
1. PHP 8.4 behaves like 8.3 here (the suite fails on any deprecation, so this is expected).
2. MariaDB 11.4 accepts the schema (uses the `UUID` type, generated columns, CHECK constraints: all supported since 10.7).
3. Whether the DB user may create triggers (status in `schema_features`).
4. Argon2id availability (the pre-flight page shows it; needed from Stage 3).
5. `.htaccess` rewriting and the deny rules under your Apache/LiteSpeed.
6. Whether `public_html/root.php` is the right pointer (the 503 error page + `storage/logs/php-error.log` will say if not).

## Backup and restore
- Database: phpMyAdmin > Export > Custom > all tables > include "Add DROP TABLE" and "structure and data"; keep the file off the server. cPanel > Backup also offers database downloads.
- Files: download `config/config.php` and `storage/uploads/` (when used) separately; code is reproducible from the repository.
- Restore: create/empty a database, Import the export, keep the same `config.php`. The `schema_migrations` table travels with the export, so `/setup` stays consistent.
- Test a restore into a spare database before you rely on it.

## Troubleshooting
| Symptom | Cause / fix |
|---|---|
| 503 JSON "service is not available" | `config/config.php` missing/invalid or `root.php` wrong. See `storage/logs/php-error.log` (or cPanel > Errors). |
| `/setup` says "contains unrelated tables" | You pointed at a database that already has tables. Create a new empty database. |
| `/setup` says database connection failed (error 1045) | Wrong user/password, or the user is not attached to the database. |
| Blank page / 500 | PHP version below 8.2 or a missing extension: run `/setup` pre-flight. |
| `/setup` is 404 | `setup_token` is empty (intended after install) or shorter than 24 characters (config rejected: check php-error.log). |
| Logs not written | `storage/` not writable: set 750/755. |
| phpMyAdmin import times out/too big | The dump is ~35 KB; if it still fails use the `/setup` page instead. |
