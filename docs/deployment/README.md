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

## Live layout: https://aryahub.ir/learning (B4.8, read this first)
The platform is served from the sub-folder **`/learning`**; the domain root belongs to another project and is not touched. The app also still works at a domain root (base path empty).
How the base path works: the web server sets `SCRIPT_NAME` (`/learning/index.php`), `Request::basePathFrom()` turns it into `/learning`, and the router only ever sees paths without it. The shell gets it as `<meta name="app-base">`, the scripts prefix every API call with it (`assets/js/core/base.js`), stylesheets use relative `url()`, and the reset email link is `app_url` + base + `/reset-password`. `app_url` stays **scheme and host only** (`https://aryahub.ir`): the Origin check compares it with the browser's `Origin` header, which never has a path. Session cookies keep `Path=/`: in production they use the `__Host-` prefix, which browsers accept only with `Path=/`.

```
/home/USER/public_html/learning/          <- CONTENTS of public/: index.php  .htaccess  assets/  + root.php (see below)
/home/USER/public_html/AryaHubPrivate/    <- app/  bin/  config/  database/  storage/  templates/  + the repo-root .htaccess
```
- `public/.htaccess` has `RewriteBase /learning/` switched on. Installing at a domain root instead? Remove that one line.
- `learning/root.php` (create it on the host; never in git): copy `public/root.php.example`. For the layout above its content is exactly
  `<?php return dirname(__DIR__) . '/AryaHubPrivate';` and nothing else. `index.php` is uploaded unchanged from the repo.
- The repo-root `.htaccess` (`Require all denied`) goes to `AryaHubPrivate/.htaccess`. It is the only thing protecting config and logs while that folder sits inside `public_html`.
- `bin/` goes to `AryaHubPrivate/bin/` (scripts refuse to run from the web). Cron, hourly: `/usr/local/bin/php /home/USER/public_html/AryaHubPrivate/bin/cron.php >/dev/null 2>&1` (take the PHP path from cPanel's Cron page).
- Fonts: put `Vazirmatn-Variable.woff2` and `OFL.txt` in `learning/assets/fonts/`. Until then the system font stack is used.
- Never edit files directly on the host: every change comes from a commit, so the host can be compared with the repository.
- **Updating: never delete `learning/` or `AryaHubPrivate/` before extracting a zip.** A normal update is one file, `aryahub-update.zip` (see *Normal updates* below). Extract overwrites files and keeps the rest. Three things exist only on the host and are not in any normal update zip: `learning/root.php`, `AryaHubPrivate/config/config.php` (holds the secrets) and `AryaHubPrivate/storage/`. Deleting the folders removes them (this happened once, see Recovery below).

**Checking the database without changing anything:**
1. `https://aryahub.ir/learning/api/health` → `{"status":"ok"}` means config is valid and the database answers (it only runs `SELECT 1`).
2. phpMyAdmin, read only (Browse): table `schema_migrations` lists applied migrations (compare with the files in `database/migrations/`, 001–011 (pending host migrations: `migrations.md`); `007_integrity_triggers.optional` depends on trigger permission, see `schema_features`); `users` shows whether a row with role `admin` exists.
3. Only if you need the pending list: put a 24+ character `setup_token` in `config.php`, open `https://aryahub.ir/learning/setup` (opening the page runs nothing; only the *Run migrations* button does), then empty `setup_token` again. Press *Run migrations* only when the pending list is not empty and `db.name` is the dedicated learning database.

**Verification after upload:** `/learning/` shows the Persian shell with styles; `/learning/api/health` is OK; `/learning/setup` is 404 (token empty); `/learning/.htaccess`, `/learning/root.php`, `/learning/x.zip`, `/AryaHubPrivate/config/config.php` and `/AryaHubPrivate/storage/logs/` are 403/404; a password-reset email links to `https://aryahub.ir/learning/reset-password?token=…`.

**Known risk: same origin as the root project.** `/learning` shares the origin `https://aryahub.ir` with the project at the domain root. A script running on any page of that project (for example through an XSS bug there) is same-origin to this app: it can call the `/learning/api/...` endpoints with the signed-in user's cookie, and the Origin check cannot tell them apart. Only a separate origin (a sub-domain) fully removes this risk; keep the root project patched until then.

**Next step (not done yet):** move `AryaHubPrivate` out of `public_html` (for example to `/home/USER/AryaHubPrivate`) and change only `learning/root.php` to return that absolute path. The `.htaccess` deny then becomes a second line of defence instead of the only one.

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
`/usr/local/bin/php /home/USER/public_html/AryaHubPrivate/bin/cron.php >/dev/null 2>&1`
(Full instructions, the font and the safety steps: `docs/deployment/host-checklist.md`.)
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

## Recovery: the host folders were deleted
Symptoms seen: first a 500 (without `root.php`, `index.php` looks for `public_html/app/autoload.php`), then after a hand-made `root.php` a 503 `UNAVAILABLE`, because `App::run` cannot load `config/config.php` (the details go only to `storage/logs/php-error.log`). The **database is not affected**: it lives in MariaDB, not in these folders.

1. Build the FULL package from a commit whose CI is green: `python tools/build-deploy-zip.py full <out-dir>` gives one `aryahub-full.zip` (it refuses to overwrite an existing file and verifies itself). Download the current `config.php` first if the host still has one: **FULL replaces it with a placeholder**. Upload it to `public_html` and Extract. Nothing is deleted first. Compared with an UPDATE package it adds:
   - `learning/root.php`, exactly `<?php return dirname(__DIR__) . '/AryaHubPrivate';` (no BOM).
   - `AryaHubPrivate/config/config.php`: a byte-for-byte copy of `config.example.php` with `CHANGE_ME` placeholders, plus `config.example.php` and the protective `.htaccess`. No secrets. Production refuses to start (503 `UNAVAILABLE`) until it is filled in.
   - `AryaHubPrivate/storage/` skeleton (`cache/`, `logs/`, `uploads/` and the protective `.htaccess`).
   - Every entry is a file with an explicit unix mode: 0644, and 0640 for `root.php` and `config.php`. There are no directory entries and no 666/777. If PHP cannot read a 0640 file on this host (500), set it to 0644. Whether cPanel's Extract applies the zip modes or its own umask is unverified on this host.
2. Edit `AryaHubPrivate/config/config.php` in File Manager: paste your saved copy, or fill in the placeholders. The values:

| Key | Value | Can it be recreated? |
|---|---|---|
| `env`, `app_url` | `production`, `https://aryahub.ir` (scheme and host only) | yes |
| `db.host/name/user/pass` | from cPanel > MySQL Databases (never `aryahubi_comments`) | the password can be reset in cPanel; the data is unaffected |
| `app_secret` | 32+ random characters | **yes.** It only signs CSRF tokens (open pages need a reload) and keys the rate-limit buckets (counters restart). Sessions, reset tokens, passwords and `users.analytics_id` do not depend on it: sessions and tokens are plain `sha256` hashes in the database, and `analytics_id` is a random UUID stored in `users` (`AuthService`, migration 001). Dataset exports stay joinable. |
| `setup_token` | empty (`/setup` off) or 24+ random characters | yes; empty is right once the database is migrated and an admin exists |
| `registration_invite_code` | the class code | the old value is only in the lost config. Existing accounts are unaffected. **Do not leave `CHANGE_ME_...`** (config validation does not reject it, so it would become the real code); empty means open registration |
| `default_group_name` | the name the existing group already has | **do not change.** If it differs from `user_groups.name`, the next registration creates a second group |
| `mail`, `session_*`, `max_recognized_devices`, `password`, `trusted_proxy_header` | as in `config.example.php` | old values are unknown after a loss; the defaults are safe |

3. Check `/learning/api/health`, then sign in.
   - **503 `UNAVAILABLE`:** read `AryaHubPrivate/storage/logs/php-error.log`. The line starting `[aryahub] bootstrap failure` names the cause.
   - **500 with an empty body:** `index.php` failed before the app started, usually because `root.php` or `AryaHubPrivate/app/autoload.php` is missing or misplaced. The message is in PHP's default log: cPanel > Metrics > Errors, or an `error_log` file next to `index.php` (the exact place depends on the host).
4. Re-check what lives outside these folders: the cron job in cPanel, and the font file in `learning/assets/fonts/` if you had uploaded one.

Keep an offline copy of `config.php` (and write down the invite code and group name), because nothing else can restore them.

## Normal updates: `aryahub-update.zip`
Build it from a commit whose CI is green: `python tools/build-deploy-zip.py update <out-dir> [ref]` (default ref HEAD). The result is **one** file, `aryahub-update.zip`, with exactly two top folders, `learning/` and `AryaHubPrivate/`. It has no `root.php`, no `config/` and no `storage/` (the script stops with an error if one is there), so extracting it over the live folders replaces the code and keeps the host-only files. Same rules as FULL: explicit modes (0644), no directory entries, `/` paths, and the zip is read back and compared with the git blobs. Use FULL only for a first install or a recovery.

1. In cPanel File Manager open **`public_html` itself**: the folder that contains `learning/` and `AryaHubPrivate/`. Check the path shown at the top before uploading.
2. Upload `aryahub-update.zip` there and Extract it there. Do not delete any folder first.
3. Check: the page source of `/learning/` loads `main.js?v=<new version>` (the version is `Version::APP` of the commit), `/learning/api/health` is OK, and sign-in works.
4. Delete `aryahub-update.zip` from `public_html` after the update (a zip in the web root is downloadable).

### Risk: extracting in the wrong folder
Every entry starts with `learning/` or `AryaHubPrivate/`, so wherever the zip is extracted it only creates or overwrites files under those two names *in that folder*. It cannot touch the root project's own files, and it never overwrites `root.php`, `config.php` or `storage/` anywhere. What goes wrong depends on the place:

| Extracted in | Result | Seen as |
|---|---|---|
| `public_html/learning/` | creates `learning/learning/…` and `learning/AryaHubPrivate/…`. The live site keeps the **old** code. The app source now also sits under the web folder `/learning/AryaHubPrivate/`; its `.htaccess` (`Require all denied`) comes with it and blocks it, provided `.htaccess` is honoured. The copy in `/learning/learning/` has no `root.php` and answers 500. | the version in the page source did not change |
| `public_html/AryaHubPrivate/` | creates `AryaHubPrivate/learning/…` and `AryaHubPrivate/AryaHubPrivate/…`, both behind the existing deny-all `.htaccess`. The live site keeps the old code. | version unchanged |
| the home folder (above `public_html`) or another non-web folder | creates `~/learning/` and `~/AryaHubPrivate/`, not served. The live site keeps the old code. | version unchanged |
| the web root of another domain or sub-domain | an extra copy of the app there: `learning/` answers 500 (no `root.php` next to it), `AryaHubPrivate/` is blocked by its `.htaccess`. The live site keeps the old code. | version unchanged |

There is a real danger only in one case: a folder that already has a different, unrelated `learning/` or `AryaHubPrivate/` folder. Its same-named files would be overwritten. On this host only `public_html` has them, and they are ours.

To clean up a wrong extract, delete **only the two folders the mistake created** (for example `public_html/learning/learning/` and `public_html/learning/AryaHubPrivate/`). Check the full path twice before deleting. Never delete `public_html/learning/` or `public_html/AryaHubPrivate/` themselves. Then extract again in `public_html`. A wrong extract does not change the database.

## Deleting a user account (0.4.0)
Admin > Users > click a user > "حذف کامل" (an admin API call, no migration). Only a **student** account can be deleted: change an administrator's role to student first.
You cannot delete yourself, and the last administrator can never be deleted. You must type the account's e-mail again; the button stays off until it matches.
One transaction does all of it; if anything fails nothing is deleted.
- **Deleted:** the account, profile, devices, sessions, reset tokens, preferences and group membership; every quiz attempt with its answers and answer history;
  ratings, reports and feedback the account wrote; XP, badges, challenge progress; tasks, notes, goals, focus sessions, streaks; analytics events and security events
  of the account; and the quizzes the account made that were never published and that nobody else touched (drafts, pending, rejected).
- **Archived, account row anonymised:** quizzes the account made that were published, or that other students attempted, rated, reported or were assigned, stay and
  (community quizzes) are archived, so other students keep their attempts and results. Content a former admin created (assignments, exams, resources, challenges,
  official quizzes) stays too; official quizzes stay published. Published quiz versions are frozen by database triggers and are never rewritten, so they keep pointing at the
  account row. When anything still points at the account, the row is kept and anonymised in place: name "حساب حذف‌شده", the unique reserved e-mail `deleted-<id>@aryahub.invalid`,
  an unusable password, disabled, a new analytics id. Nobody can sign in as it (registering on `@aryahub.invalid` is refused), and it is not in the user list, leaderboards or
  exports. When nothing points at the account, the row is deleted completely. Do not enable or edit an anonymised row.
- **Before migration 010:** the deletion works the same; it leaves `answer_saves` alone until `010_answer_saves.sql` is listed in `schema_migrations` (the table does not exist before). Code and migration may be deployed in either order.
- **Kept:** the admin log (`audit_log`). Its rows keep only internal ids and times, never a name or an e-mail; rows the deleted account wrote as an actor lose the actor.
  The entry `user.deleted` records the internal id of the account and two counts (quizzes deleted, quizzes archived).
- **Effects on others:** the creator score of quiz creators and the average rating of quizzes can change a little, because the deleted account's attempts and ratings are gone.
- **Not covered:** database backups and files you exported earlier (see the dataset dictionary). Remove the account from backups yourself if the request requires it.
Upload: the PHP files of the release and the page files `assets/js/pages/admin/users.js`, `assets/js/api/admin.js`, `assets/js/core/fa.js` and `assets/css/components.css`.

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

## 0.5.0 additions
- **Content suggestions** (`#/suggestions`, `#/admin/suggestions`): needs migration 011 (`migrations.md`). The text students write is stored only in that table.
- **Sample content** (optional, never automatic): `php bin/seed-sample.php <admin e-mail> --yes` creates items titled "نمونه: …". Without SSH, run it once as a
  one-off cron job (`/usr/local/bin/php /home/USER/public_html/AryaHubPrivate/bin/seed-sample.php admin@example.com --yes`) and delete the job after the first run.
  There is no remover: archive the items in the admin pages. Run it only if students may see sample items.
- **Export** `student_weekly`: no migration.
