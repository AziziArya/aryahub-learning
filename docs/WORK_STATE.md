# Work state: the 0.7.0 multi-phase task

Read this first when resuming. Owner's standing rules for this task: commit per phase, never push, nothing on the host, never touch `aryahubi_comments`, DB changes additive only and every migration-dependent feature gated (the site must work before the migration is run), API changes additive only (stop and ask otherwise), all UI text in `core/fa.js`, design per `docs/DESIGN_SYSTEM.md`, no hidden data recording (UI sentence + dataset dictionary), never store raw AI input/output, no consent UI, single admin (no teacher role), do not weaken or delete tests, report UNKNOWN for anything not run.

Final deliverables: version 0.7.0, migration guide for the host, `aryahub-update.zip` from the final commit, report with 8 items (commits, files, migrations, test numbers, unverified/not done, proposals, risks, push/upload/migrate steps).

Test command: `php tests/run.php` on PHP 8.3 and 8.4, `node --input-type=module --check` per module, `node tools/check-js-imports.mjs public/assets/js`.

## Phases
| Phase | State | Commit | Tests |
|---|---|---|---|
| A preparation | done | this commit | baseline PHP 8.4.28: 327 tests, 326 passed, 1 skipped; js-syntax 69/0; js-import 40/0 |
| B foundations (time, dialog, password help, temporary password, backup, .htaccess) | todo | | |
| C PWA and offline queue | todo | | |
| D quiz engine v2, AI import | todo | | |
| E language quizzes | todo | | |
| F mistakes, spaced repetition, missions | todo | | |
| G planner | todo | | |
| H community groups, weekly challenge, search | todo | | |
| I dark theme, font size, my data | todo | | |
| J admin tools | todo | | |
| K TOTP (optional) | todo | | |
| Final: checks, docs, 0.7.0, zip | todo | | |
