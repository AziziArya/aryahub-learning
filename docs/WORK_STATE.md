# Work state: the 0.7.0 multi-phase task

Read this first when resuming. Owner's standing rules for this task: commit per phase, never push, nothing on the host, never touch `aryahubi_comments`, DB changes additive only and every migration-dependent feature gated (the site must work before the migration is run), API changes additive only (stop and ask otherwise), all UI text in `core/fa.js`, design per `docs/DESIGN_SYSTEM.md`, no hidden data recording (UI sentence + dataset dictionary), never store raw AI input/output, no consent UI, single admin (no teacher role), do not weaken or delete tests, report UNKNOWN for anything not run.

Final deliverables: version 0.7.0, migration guide for the host, `aryahub-update.zip` from the final commit, report with 8 items (commits, files, migrations, test numbers, unverified/not done, proposals, risks, push/upload/migrate steps).

Test command: `php tests/run.php` on PHP 8.3 and 8.4, `node --input-type=module --check` per module, `node tools/check-js-imports.mjs public/assets/js`.

## Phases
| Phase | State | Commit | Tests |
|---|---|---|---|
| A preparation | done | this commit | baseline PHP 8.4.28: 327 tests, 326 passed, 1 skipped; js-syntax 69/0; js-import 40/0 |
| B foundations (time, dialog, password help, temporary password, backup, .htaccess) | done | see git log (phase B) | PHP 8.4.28 and 8.3.37: 338 tests, 337 passed, 1 skipped; js-syntax 70/0; js-import 41/0; node --test tests/js: 3/0 |
| C PWA and offline queue | done | see git log (phase C) | PHP 8.4.28 and 8.3.37: 345 tests, 344 passed, 1 skipped; js-syntax 73/0; js-import 41/0; node tests 11/0; local headless Chrome: worker, install criteria, offline save, offline page, resend, update bar |
| D quiz engine v2, AI import | done | see git log (phase D) | PHP 8.4.28 and 8.3.37: 354 tests, 353 passed, 1 skipped; js-syntax 76/0; js-import 42/0; node tests 14/0; headless Chrome: prompt, errors, preview, save, matching/ordering/fill-blank attempt and result, admin pages |
| E language quizzes | done | see git log (phases E and F) | PHP 8.4.28 and 8.3.37: 360 tests, 359 passed, 1 skipped; js-syntax 79/0; js-import 43/0; node tests 14/0; headless Chrome: notebook, flashcard, dashboard cards at 390px and 1280px |
| F mistakes, spaced repetition, missions | done | see git log (phases E and F) | same run |
| G planner | done | see git log (phase G) | PHP 8.4.28 and 8.3.37: 366 tests, 365 passed, 1 skipped; js-syntax 81/0; js-import 44/0; node tests 17/0; headless Chrome: create, checklist, proposal, move, four views at 390px and 1280px |
| H community groups, weekly challenge, search | done | see git log (phase H) | PHP 8.4.28 and 8.3.37: 373 tests, 372 passed, 1 skipped; js-syntax 85/0; js-import 46/0; headless Chrome: create group, add quiz, search, admin weekly challenge, dashboard card |
| I dark theme, font size, my data | done | see git log (phase I) | PHP 8.4.28 and 8.3.37: 375 tests, 374 passed, 1 skipped; js-syntax 88/0; js-import 47/0; node tests 20/0; contrast of the listed pairs: lowest 5.10 light, 7.22 dark; headless Chrome: dark and extra-large text on six pages at 390px, dashboard at 1280px |
| J admin tools | done | see git log (phase J) | PHP 8.4.28 and 8.3.37: 378 tests, 377 passed, 1 skipped; js-syntax 89/0; js-import 48/0; headless Chrome: status, analytics, logs filter, moderation at 390px and 1280px |
| K TOTP (optional) | not done (deliberate) | | |
| Final: checks, docs, 0.7.0, zip | done | see git log (release) | PHP 8.4.28 and 8.3.37: 378 tests, 377 passed, 1 skipped; node tests 20/0; headless Chrome: upgrade path 011 to 016, temporary password and new-password flow, forgot page |

## Notes for the final report
- Migrations so far: 012_temporary_passwords.sql.
- Phase B: new config key `password_reset_email` (default false, absent on the host = off). Existing e-mail reset tests switch it on.
- `node --test tests/js/*.mjs` is a local check; CI does not run it (changing CI needs the owner's approval).
- `.htaccess` blocking rule and the backup cron are unverified on the host.
- Root cause of garbled date order: `bdi { direction: ltr }` in base.css (fixed).
- Phase C unverified (UNKNOWN): real Android/iOS devices, the install prompt UI, iOS standalone and safe areas, LiteSpeed headers for sw.js and the manifest type. The desktop app browser pane cannot register service workers; the check used headless Chrome.
- Phase C added an optional `ifUpdatedAt` field to PATCH tasks and notes (409 EDIT_CONFLICT).
- Phase D: migration 013_app_settings.sql (gate: without it student quizzes always need approval). The new question types need no migration (questions.metadata.kind). Behaviour change to mention: a student can now take their own published private quiz; the two achievement counters for published community quizzes count public ones only.
- Phase D unverified: real chatbot outputs (the broken-input tests are hand-written imitations).
- Phases E and F: migration 014_review.sql (gate: before it the notebook and settings are off; flashcards of a quiz still work). The streak freeze is a separate 'gentle' count on the mission card (one rest day in seven); the official streak is unchanged. A quiz that hides answers never enters the notebook.
- Phases E and F unverified (UNKNOWN): speech on real devices (voices differ per device; the button hides without a matching voice), mouse drag in matching.
- Phase G: migration 015_planner.sql (gate: the planner page says it is not active; tasks work as before). No system notifications: without a push service the browser could only notify while the page is open, so none were written; reminders are in-app (nav count, dashboard line).
- Phase G unverified (UNKNOWN): drag and drop with a real mouse, offline create from the planner in a browser (the queue itself is tested).
- Phase H: migration 016_study_groups.sql (gate: groups and weekly challenge off before it; search works without it). Group quizzes are limited to official or approved public quizzes, so a group never shows unreviewed content; private group-only quizzes are NOT built (needs the owner's decision). No QR code (it needs an encoder; none written). Short names and hiding from rankings already existed.
- Phase H unverified (UNKNOWN): joining from a second real account in a browser (covered by PHP tests), clipboard copy of the share link.
- Phase I: no migration. No automated accessibility audit tool was available; only the contrast pairs are measured. Screen reader and keyboard-only passes: UNKNOWN.
- Phase J: no migration. FrontendNavTest's admin route/tab count went from 11 to 12 for the new status page. Moderation queue, reports and the publishing setting already existed; admin tables already scroll inside their box.
- Phase K not done: with one admin, no SSH and no way to test the host clock or the owner's authenticator from here, the risk of a complete lock-out cannot be tested end to end; the task says not to build it in that case.

## 0.8.0 (admin content intake)
| Phase | State | Notes |
|---|---|---|
| 1 file upload (migration 017) | done | PHP 8.4.28: 382 tests, 381 passed, 1 skipped; headless Chrome upload by drop and paste at 1280px and 390px. Zip is not accepted (not needed). |
| 2 bulk import, chatbot entry, copy | done | no migration |\n| 3 keyboard forms, searchable subject, bulk change | done | no migration |
| final: 0.8.0, docs, zip | done | PHP 8.4.28 and 8.3.37: 388 tests, 387 passed, 1 skipped; node tests 23/0; headless Chrome before and after migration 017 |

0.8.1: subjects and topics by name, subject merge; no migration. PHP 8.4.28 and 8.3.37: 392 tests, 391 passed, 1 skipped; node tests 25/0.

# 0.9.0 Study Room (A, B, C)
Owner's rules for this task: after **each** stage a separate commit, update zip, upload list, tests and report; then wait for approval before the next stage. Screenshots (390px and desktop, light and dark) after A (clocks) and B (scenes). Sound only after the first touch, with a clear Persian message when refused; say honestly in the UI that iOS gives no bell in the background. Never push.

| Stage | State | Tests |
|---|---|---|
| A clocks, rhythms, ritual, planner link (migration 018) | approved | PHP 8.4.28 and 8.3.37: 397 tests, 396 passed, 1 skipped; js-syntax 104/0; js-import 49/0; node --test 28/0; headless Chrome: five faces at 390px and 1280px in both themes, start, pause, reload, early finish, natural end (times moved back in a throw-away database), reflection, break, before-migration state |
| B scenes, sound mixer, garden (migration 019), bell fixes | approved | PHP 8.4.28 and 8.3.37: 400 tests, 399 passed, 1 skipped; js-syntax 115/0; js-import 49/0; node --test 32/0; headless Chrome: six scenes at 390px and 1280px in both themes (all animate), reduced motion still, low-power mode, each sound channel rendered offline (non-silent, no clipping), bell test button, mix save and reload, growing plant, before-migration state |
| B+ usability: menu entry, home card, button row with panels, the stray "null" | approved | PHP 8.4.28 and 8.3.37: 402 tests, 401 passed, 1 skipped; js-syntax 118/0; js-import 49/0; node --test 33/0; headless Chrome: bar at 320/360/390, taps to start, keyboard and focus, before/after screenshots |
| C XP, missions, streak and shield, heatmap, together, week card (migration 020) | done, waiting for approval; not pushed | PHP 8.4.28 and 8.3.37: 410 tests, 409 passed, 1 skipped; js-syntax 121/0; js-import 49/0; node --test 36/0; headless Chrome: progress, statistics and locked scenes at 390px and 1280px in both themes, home card with zero, locked choice refused (409), "together" line, week picture |

Only a real device can confirm: the bell (and that it is silent on a locked or background iPhone), wake lock, real full screen, timer after a long time in the background.
Stage C choices: a streak day needs 25 minutes; mission XP is paid when the room reads progress that day; weeks start on Saturday; looks above level 1: faces analog (2), ring (3); scenes cafe (2), library (3), forest (4), city (5); plants cypress (2), pomegranate (4). Not built: chat, names, rankings, push messages, admin page, export of intention or reflection.

## After stage C (2026-12-08, stage C approved)
Separate commits: bidi in the study room; presence rows removed without cron; administrator has every locked look; brand shown as AryaHub; quick add in the workspace and study room. PHP 8.4.28 and 8.3.37: 413 tests, 412 passed, 1 skipped; node --test 39/0; js-syntax 124/0; js-import 49/0. Not pushed. Unlock levels unchanged, waiting for the owner's decision (days: level 2 = 2/1, 3 = 7/4, 4 = 15/8, 5 = 27/14 at 30/60 XP a day). Quick add: only the administrator can create a new subject (no student API for it).
Permanent deletion (administrator): hard delete, no required migration, optional 021. PHP 8.4.28 and 8.3.37: 420 tests, 419 passed, 1 skipped; node --test 39/0. Not pushed.

## After permanent deletion: clock width and one XP total (no migration)

- Study clock is capped relative to its container. Measured in headless Chrome at 320, 360, 390 and 420px, all faces and sizes, with and without a scene: nothing leaves the view or the ring. Not checked on a real phone.
- Workspace overview shows the total XP (same source as the progress page) with the last seven days as a note.
- Local tests: 423, 422 passed, 1 skipped (PHP 8.3.37 and 8.4.28); `node --test` 39. CI and host: UNKNOWN.

## Rankings for students only; invite code field (no migration)

- XP and creator rankings, group quiz results and the creator card count student accounts only. An administrator in a group stays a listed member, last and without points. The weekly challenge already did this.
- Registration form: invite code is required. The server asks for it only when `registration_invite_code` is set; with an empty value the form still asks and the server ignores what is typed.
- Local tests: 425, 424 passed, 1 skipped (PHP 8.3.37 and 8.4.28); `node --test` 39. CI and host: UNKNOWN.

## Administrator is not a student (no migration)

- The administrator cannot start, answer or submit a quiz or rate one (403 `ADMIN_READ_ONLY`) and earns no XP. Reading and the admin preview are unchanged. Stored rows are kept.
- Not counted: studying together, community quiz attempts, averages and stars, study group sizes and the size limit.
- Tag beside the administrator name (header, group member list; `isAdmin` is added only to that row). Admin home at `#/`. Invite field says required only when a code is configured. Assignment and exam descriptions keep new lines.
- Local tests: 434, 433 passed, 1 skipped (PHP 8.3.37 and 8.4.28); `node --test` 39. CI and host: UNKNOWN.

## Student feedback: clock font, suggestions place, menu buttons (no migration)

- Study clock digits are Latin, with a "clock font" setting (mono, round, narrow, bold, digital) kept in `study_prefs.settings`. Fonts hold digits and colon only: two DejaVu subsets and three drawn for this project (`tools/build-clock-fonts.py`). The date line under the clock stays Persian.
- The suggestions link left the menu; the student home ends with a contact card. Items under the menu are outline buttons.
- Local tests: 438, 437 passed, 1 skipped (PHP 8.3.37 and 8.4.28); `node --test` 39. Headless Chrome: clock at 320, 360, 390, 420 (idle and running) and 1280 (idle), no overflow. CI and host: UNKNOWN.

## Three quick bugs: quiz prompt language and JSON, the migration 021 message (no migration)

- The AI quiz prompt is English only: no language field, the example holds no Persian text, `language: "en"` is sent in the example. Stored quizzes and the import contract are unchanged (the server still accepts any `language` code; the quiz `language` is only used for reading aloud).
- The prompt asks for one valid JSON in one code block, nothing else, with escaping. The server already ignores fences and text around the JSON (`QuizImport::parse`), so nothing changed there.
- "Run migration 021" is now shown only while the live delete triggers are still the strict ones (read from `information_schema.triggers`). If 021 is in place and a trigger still refuses, the answer is `PURGE_BLOCKED` (409) with a different text. The cause of the message on the real host is **UNKNOWN**: setup's `Run migrations` was tested locally and works (strict triggers, then run, then run again). To find it on the host: the "Optional feature" lines the setup page prints after `Run migrations`, and the result of `SELECT trigger_name, LOCATE('aryahub_purge', action_statement) FROM information_schema.triggers WHERE trigger_schema = DATABASE()`.
