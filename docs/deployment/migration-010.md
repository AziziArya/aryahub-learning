# Migration 010 on the host (answer history)

`database/migrations/010_answer_saves.sql` adds one table, `answer_saves` (see `docs/analytics/dataset-dictionary.md`, dataset `answer_events`).
It creates a new, empty table and changes no existing table or row. It has **not** been run on the host. Nothing on the host is
changed by uploading the code alone.

## Why the order is safe
The application records answer history only once `schema_migrations` lists `010_answer_saves.sql` (`AnswerHistory::enabled()`).
Until then saving answers works exactly as before, and the export answers `answer_events` with 409 `MIGRATION_PENDING`.
So the code can be uploaded first and the migration run later, and the migration can be rolled back without touching the code.

## Steps
1. **Upload the code** (normal `aryahub-update.zip`, extracted in `public_html`). Check `/learning/api/health` and that a quiz can be
   taken. Nothing is recorded yet.
2. **Back up the learning database first.** cPanel > phpMyAdmin > select the *learning* database (the one in `config.php` `db.name`,
   never `aryahubi_comments`) > **Export** > Quick > SQL > Go. Keep the `.sql` file offline. (cPanel > Backup > *Download a MySQL
   Database Backup* of the same database is equivalent.)
3. **Run the migration with the app's own runner, `/setup`.** In File Manager set a 24+ character `setup_token` in
   `AryaHubPrivate/config/config.php`, open `https://aryahub.ir/learning/setup`, check that *Pending migrations* shows exactly
   `010_answer_saves.sql` and that all pre-flight checks pass, then press *Run migrations*. Afterwards set `'setup_token' => ''`
   again (`/setup` is then 404).
   Do not import `database/dist/aryahub-schema.sql` on the existing database: that file is only for an empty database.
4. **Check.** `/setup` (before emptying the token) shows *Pending migrations: none*. In phpMyAdmin (read only, Browse) the table
   `answer_saves` exists and `schema_migrations` has a row `010_answer_saves.sql`. Take a quiz as a test student, change one answer:
   `answer_saves` gets rows with `action` `set` and `change`. The admin export of `answer_events` answers 200.

## If something goes wrong
- **The runner reports an error:** MariaDB cannot roll back DDL, but 010 is a single `CREATE TABLE`, so either the table exists or
  not, and the migration is recorded only after it succeeded. Read the error on the page; the site keeps working (recording stays
  off while 010 is not recorded). Fix and press *Run migrations* again.
- **Roll back (keep the code):** in phpMyAdmin > the learning database > SQL, run
  `DELETE FROM schema_migrations WHERE name = '010_answer_saves.sql';` then `DROP TABLE answer_saves;`
  (in this order: recording stops before the table goes). This deletes the recorded history only; quizzes, answers and scores are
  untouched. `/setup` then lists 010 as pending again.
- **Restore the backup** only if something else was damaged: Import the file from step 2 into the learning database. Everything
  written after the backup (new attempts, answers, users) is lost, so prefer the targeted rollback above.

## Size and retention
One row per answer change (a few per question, about 100 bytes each). For a class this stays small; a retention rule (for
example deleting rows older than a school year in `bin/cron.php`) is not implemented and is a decision for later.
Unverified on the host: the `/setup` run itself, and the table's privileges on this cPanel account (it needs only `CREATE`).
