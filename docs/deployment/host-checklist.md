# Host checklist: font, cron, safety

Everything here is done by the owner in cPanel. None of it was run or verified on the host from this repository.

## 1. Vazirmatn font
Files needed (both, from the official Vazirmatn release, SIL Open Font License):

| File | Repository path | Host path |
|---|---|---|
| `Vazirmatn-Variable.woff2` (variable weight font; rename the release file if needed) | `public/assets/fonts/` | `public_html/learning/assets/fonts/` |
| `OFL.txt` (the licence text, required when the font is redistributed) | `public/assets/fonts/` | `public_html/learning/assets/fonts/` |

- Preferred: add both to the repository. `tools/build-deploy-zip.py` then ships them in every update and `tests/FontFilesTest.php` checks them.
- Alternative: upload them by hand into the host folder. Extracting an update zip does not remove them, but they are not in the repository and a full recovery must bring them again.
- No code change is needed: `assets/css/fonts.css` already points at `../fonts/Vazirmatn-Variable.woff2` (relative, so it works under `/learning`).
- Check: open the site, developer tools > Network, filter "woff2": status 200. Until then the system font is used.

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
