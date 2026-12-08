# Host migrations up to 0.9.0

The site keeps working **before** any of these is run: each feature that needs a new table stays switched off. Every file only creates new, empty tables.
Which of them the host already has is **UNKNOWN** from the repository (010 and 011 were never reported as run); `/setup` shows the pending list.

| File | Adds | Switched off until it is run |
|---|---|---|
| `010_answer_saves.sql` | `answer_saves` | answer history, `answer_events` export, answer-time and change views (details: `migration-010.md`) |
| `011_content_suggestions.sql` | `content_suggestions` | suggestions |
| `012_temporary_passwords.sql` | `temporary_passwords` | temporary passwords set by the admin |
| `013_app_settings.sql` | `app_settings` | publishing mode setting (student quizzes then always need approval) |
| `014_review.sql` | `review_items`, `review_prefs` | review notebook and its settings (quiz flashcards still work) |
| `015_planner.sql` | `task_plans`, `planner_prefs`, `planner_templates` | planner (ordinary tasks work as before) |
| `016_study_groups.sql` | `study_groups`, `study_group_members`, `study_group_quizzes`, `weekly_challenges` | study groups and weekly challenge (search works) |
| `017_content_files.sql` | `content_files` | file attachments (content forms, bulk import and bulk changes work without it) |
| `018_study_room.sql` | `study_prefs`, `study_sessions` | study room settings, intention, state of mind and reflection (the clock and the timer work without it) |
| `019_study_world.sql` | `study_mixes`, `study_plants` | saved sound mixes and the study garden (scenes and sounds work without it) |
| `020_study_presence.sql` | `study_presence` | "studying together" (missions, streak, rewards, statistics and the week picture work without it) |

`021_purge_triggers.optional.sql` (needed for permanent deletion of a published quiz **only where** `schema_features` shows `integrity_triggers` as enabled): redefines the three delete triggers of 007 so the administrator's deletion passes. It runs with the same *Run migrations* press and is recorded as `purge_triggers` in `schema_features`. Without it, deleting a published quiz on such a host is refused with a message and nothing changes. If the host has no trigger privilege there is nothing to do.

## The study room release (0.9.0): 018, 019 and 020 together
The host has release `10485ce` (0.8.1). The one cumulative zip brings all of the study room; *Run migrations* then applies 018, 019 and 020 in one press (plus any older file still pending). All three only create new tables. After running, check in the room: save a clock face, save a sound mix, finish one short session and see the plant, and turn on «با هم مطالعه می‌کنیم» in *پیشرفت*. Old presence rows are cleared by every heartbeat and every opening of the study room, so cron is not required for it.

`007_integrity_triggers.optional.sql` is separate: it depends on the trigger privilege and is not counted as missing.

## Steps
1. Back up the **learning** database: phpMyAdmin > that database > Export. Never open `aryahubi_comments`.
2. Upload `aryahub-update.zip`, extract it in `public_html` itself, check `https://aryahub.ir/learning/api/health` (`{"status":"ok"}`) and sign in. Stop here if anything is wrong.
3. Put a random setup token of 24 or more characters in `AryaHubPrivate/config/config.php` (`setup_token`).
4. Open `https://aryahub.ir/learning/setup`, enter the token, read *Pending migrations* (expected: the files of the table above that were not run yet), press *Run migrations* once.
5. Expected: each pending file is listed as applied, none as failed. In phpMyAdmin `schema_migrations` now lists them.
6. Set `'setup_token' => ''` again. `/learning/setup` must answer 404.
7. Check: *مدیریت › وضعیت سایت* says all migrations ran; open the planner, the review notebook and the groups page. Then in *مدیریت › محتوا › منابع*: add one small PDF, download it again as a student, delete it.

If a file fails, the earlier ones stay applied and their features work; note the message and do not edit the migration file.

## Rolling back
In phpMyAdmin on the learning database. Run the `DELETE` line first (the application stops using the table), then the `DROP`. The data in those tables is lost; nothing else is touched.

    -- 020  (only the short-lived presence rows are lost)
    DELETE FROM schema_migrations WHERE name = '020_study_presence.sql';
    DROP TABLE study_presence;

    -- 019  (saved mixes and the garden are lost; focus sessions stay)
    DELETE FROM schema_migrations WHERE name = '019_study_world.sql';
    DROP TABLE study_plants, study_mixes;

    -- 018  (focus sessions and their minutes stay; only the room's own data is lost)
    DELETE FROM schema_migrations WHERE name = '018_study_room.sql';
    DROP TABLE study_sessions, study_prefs;

    -- 017  (afterwards also delete the folder AryaHubPrivate/storage/uploads/content, or the files stay on disk)
    DELETE FROM schema_migrations WHERE name = '017_content_files.sql';
    DROP TABLE content_files;

    -- 016
    DELETE FROM schema_migrations WHERE name = '016_study_groups.sql';
    DROP TABLE study_group_quizzes, study_group_members, study_groups, weekly_challenges;

    -- 015
    DELETE FROM schema_migrations WHERE name = '015_planner.sql';
    DROP TABLE task_plans, planner_prefs, planner_templates;

    -- 014
    DELETE FROM schema_migrations WHERE name = '014_review.sql';
    DROP TABLE review_items, review_prefs;

    -- 013
    DELETE FROM schema_migrations WHERE name = '013_app_settings.sql';
    DROP TABLE app_settings;

    -- 012  (accounts that still have a temporary password keep it as an ordinary password: reset those first)
    DELETE FROM schema_migrations WHERE name = '012_temporary_passwords.sql';
    DROP TABLE temporary_passwords;

    -- 011
    DELETE FROM schema_migrations WHERE name = '011_content_suggestions.sql';
    DROP TABLE content_suggestions;

For 010 see `migration-010.md`.

Tried locally: new code on a database with 001-011 (25 pages, no error box), then 012-016 applied and the same pages again. The rollback blocks for 011-016 were run once on a local MariaDB 11.4 database and the migrations applied again. The `/setup` run, the account's `CREATE` privilege and the rollbacks are unverified on the host.

0.8.0, locally: with 017 removed the content and resource pages loaded and said upload is off; after applying it again they worked. Its rollback lines were run that way once.
