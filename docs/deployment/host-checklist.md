# Host checklist: font, cron, safety

Everything here is done by the owner in cPanel. None of it was run or verified on the host from this repository.

## Open discrepancy: the database name (not corrected on purpose)
The owner reports that the documentation names the learning database `aryahubi_aryahubi_learning`, while the host's phpMyAdmin shows `aryahubi_learning`.
In the tracked files of this repository only `aryahubi_learning` appears, as an example (`docs/deployment/README.md`, ADR-0002). Which name the live
`config.php` uses is **UNKNOWN** here (that file is never read). Before any database action, pick the database named by `db.name` in the host's `config.php`.

## 1. Vazirmatn font
`public/assets/fonts/` holds `Vazirmatn-Variable.woff2` (release v33.003, renamed) and its licence `OFL.txt`. `tools/build-deploy-zip.py` ships both
to `public_html/learning/assets/fonts/` with every package built from this commit on; nothing is done by hand.

Check after the upload (unverified on the host): developer tools > Network, filter "woff2": status 200.

## 2. Cron (hourly)
What it does (`bin/cron.php`): removes old rate-limit counters and expired sessions and reset tokens, submits timed-out quiz attempts, closes abandoned
attempts and focus sessions. It deletes no accounts, quizzes or results.

1. cPanel > **Cron Jobs** > Add. Schedule: once per hour (`0 * * * *`).
2. Command (replace `USER`; take the PHP path shown on that cPanel page, often `/opt/cpanel/ea-php84/root/usr/bin/php`):

       /opt/cpanel/ea-php84/root/usr/bin/php /home/USER/public_html/AryaHubPrivate/bin/cron.php >/dev/null 2>&1

3. Check after one hour: `AryaHubPrivate/storage/logs/app-YYYY-MM-DD.log` contains `cron sweep` and `cron ran`.
   For the first run you may drop `>/dev/null 2>&1` so cPanel mails the output (`ok`, or the error), then add it back.
- If `AryaHubPrivate` is moved (section 3), change the path in the cron command too.
- Remove the job to stop it; nothing else depends on it.

## 3. Safety
Do these one at a time, and check `/learning/api/health` after each.

### Check that private files are not served
Each of these must answer 403 or 404: `/learning/root.php`, `/learning/.htaccess`, `/AryaHubPrivate/config/config.php`,
`/AryaHubPrivate/storage/logs/`, `/AryaHubPrivate/database/dist/aryahub-schema.sql`. `/learning/setup` must be 404 (empty `setup_token`).

### Backups before any change
Database: phpMyAdmin > the **learning** database (never `aryahubi_comments`) > Export. Files: download `AryaHubPrivate/config/config.php`.

### Move `AryaHubPrivate` out of `public_html` (recommended)
Risk: a wrong path takes the site down (500) until corrected. Nothing is lost if you move, not copy-and-delete.
1. Back up `config.php` and the database. Write down the current content of `learning/root.php`.
2. File Manager > Move `public_html/AryaHubPrivate` to `/home/USER/AryaHubPrivate`.
3. Edit `learning/root.php` to exactly `<?php return '/home/USER/AryaHubPrivate';`
4. Check `/learning/api/health`, sign in, take a quiz. Update the cron command.
5. Roll back: move the folder back and restore the old `root.php` line.
- Afterwards `aryahub-update.zip` must no longer be extracted blindly: it would create a new `public_html/AryaHubPrivate`. Extract it into a temporary
  folder and copy `AryaHubPrivate/` over `/home/USER/AryaHubPrivate` and `learning/` over `public_html/learning`.

### `.htaccess`
No change is needed. Do not edit `.htaccess` files on the host; they come from the repository.

## Database backup (cron)

`bin/backup.php` writes a gzipped SQL dump of the application database (only that one) to `AryaHubPrivate/storage/backups/` and keeps the newest 14. It runs from the command line only and does not use `mysqldump`. Not yet run on the host.

cPanel > Cron Jobs, once a day (adjust the PHP path and the account name):

```
30 2 * * * /usr/local/bin/php /home/CPANELUSER/public_html/AryaHubPrivate/bin/backup.php >> /home/CPANELUSER/aryahub-backup.txt 2>&1
```

Expected line: `backup: aryahub-YYYYMMDD-HHMMSS.sql.gz (N tables, N rows, N bytes), removed N old`. The names are UTC. The files hold personal data: download them over HTTPS or SFTP only, and delete local copies you no longer need. A copy on the same host is lost with the host: download one from time to time.

Restore: create a NEW empty database, import the `.sql.gz` file with phpMyAdmin > Import, check it, and only then point `db.name` in `config.php` at it. Do not import over the live database and never into `aryahubi_comments`.

## Blocked file types (`learning/.htaccess`)

Requests for `.zip .gz .tar .bak .log .sql` files under `learning/` should answer 403. The earlier `<FilesMatch>` rule did not do this on the host. The likely causes (not confirmed): LiteSpeed does not accept the inline `(?i)` flag in `<FilesMatch>`, or serves static files without applying it. A `RewriteRule ... [F]` was added. Check after upload: put an empty `check.sql` in `learning/`, open `https://aryahub.ir/learning/check.sql`, expect 403, then delete the file. This rule does not cover files elsewhere in `public_html`.

## Moving `AryaHubPrivate` out of `public_html` (guide only; do it yourself, when you choose)

1. Take a backup (`bin/backup.php`) and download `AryaHubPrivate/config/config.php` to a safe place.
2. In File Manager, move `public_html/AryaHubPrivate` to `/home/CPANELUSER/AryaHubPrivate` (move, do not copy: no second copy with the config should stay under the web root).
3. Edit `public_html/learning/root.php` to `<?php return '/home/CPANELUSER/AryaHubPrivate';`.
4. Open `https://aryahub.ir/learning/api/health`: expect `{"status":"ok"}`. If not, move the folder back and restore the old `root.php`.
5. Update both cron commands to the new path, and check `config.php` for a `storage_path` or `root` entry pointing at the old place.
6. Later updates: the update zip extracts `AryaHubPrivate/` inside `public_html`. After the move, extract only its `learning/` folder there and its `AryaHubPrivate/` folder in your home directory.

## Web app (0.7.0)

After upload check: `https://aryahub.ir/learning/sw.js` answers 200 with `Cache-Control: no-cache`; `https://aryahub.ir/learning/assets/manifest.webmanifest` answers 200 (type `application/manifest+json`). On a phone, install from the browser and open it once online, then once in airplane mode (expect the offline page). Each release must change `Version::APP`, `RELEASE` in `sw.js` and the `?v=` values in `offline.html` together (a test enforces this).

Offline behaviour: only creating/editing tasks and notes and ticking a task are queued; quizzes, goals, focus and deletes are not. The app must already be open: opening it without a connection shows the offline page. An edit never overwrites a newer server version; it is saved as a copy marked «(نسخهٔ آفلاین)». If the server received a create but the answer was lost, sending again can create a duplicate.

## File attachments (0.8.0)

- Files go to `AryaHubPrivate/storage/uploads/content`. The folder must be writable by PHP. Check once that `https://aryahub.ir/AryaHubPrivate/storage/uploads/` answers 403.
- **`bin/backup.php` saves the database only.** Back up `storage/uploads` yourself (File Manager > Compress, then download; delete the archive from the server).
- PHP limits: the content page shows `upload_max_filesize` and `post_max_size`. To raise them use cPanel > MultiPHP INI Editor. The app's own limit (default 10 MB per file, 500 MB in all) is set on the content page and needs migration 013.
- Accepted: pdf, png, jpg, webp, txt, docx, pptx, xlsx. Zip is not accepted.
- Not verified on the host: that LiteSpeed delivers downloads complete (the dataset exports once arrived empty because of server compression). Downloads are sent as `application/octet-stream` with identity encoding; if one arrives empty, report it.
