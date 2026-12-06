# Pending host migrations: 010 and 011

Neither has been run on the host. Both only create a new, empty table; no existing table or row changes.

| Order | File | Adds | Until it is listed in `schema_migrations` |
|---|---|---|---|
| 1 | `010_answer_saves.sql` | `answer_saves` | Answer history is not recorded; the `answer_events` export answers 409 `MIGRATION_PENDING`. Details: `migration-010.md`. |
| 2 | `011_content_suggestions.sql` | `content_suggestions` | The suggestion pages say the feature is not active (409 `MIGRATION_PENDING`). Everything else works. |

Code and migrations may be deployed in either order: account deletion and all other features work before and after.
`/setup` runs **all** pending files in numeric order with one button, so uploading 0.5.0 and pressing it once applies both.
To run only 010, do it **before** uploading the 0.5.0 package (the 011 file is not on the host yet).

## Steps
1. Back up the **learning** database (phpMyAdmin > Export). Never touch `aryahubi_comments`.
2. Upload `aryahub-update.zip` and check `/learning/api/health`.
3. Set a 24+ character `setup_token` in `AryaHubPrivate/config/config.php`, open `/learning/setup`, read the *Pending migrations* list,
   press *Run migrations*, then set `'setup_token' => ''` again.
4. Check: `schema_migrations` lists the files; as a test student send one suggestion; it appears under *مدیریت › پیشنهادها*.

## Rolling back 011
In phpMyAdmin, in this order (the application stops using the table before it disappears):

    DELETE FROM schema_migrations WHERE name = '011_content_suggestions.sql';
    DROP TABLE content_suggestions;

This deletes the suggestions only.

Unverified on the host: the `/setup` run and the account's `CREATE` privilege.
