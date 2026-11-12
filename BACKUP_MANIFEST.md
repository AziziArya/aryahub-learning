Project: AryaHub Learning

Backup Type:
Full Workspace Snapshot (taken as-is; nothing deleted, rebuilt, fixed, or re-run for the backup)

Backup Date:
2026-11-07

Development Status:
Wave 1 (core product backend) complete. Wave 2 in progress: Workspace and Gamification implemented with tests; Community, Moderation and Feedback implemented but only partly tested; Analytics aggregates, export and admin tools not started. Frontend: foundation only. Waves 2 and 3 not reported to the owner as complete.

Last Known Checkpoint:
End of Wave 1 report (documented as 165/165 tests). Work after it (Wave 2) has no checkpoint report; the project documents were not updated for it.

Completed Modules:
Foundation, Authentication/devices/sessions, Academic content, Quiz engine, Admin users/devices/content/quiz authoring, rate limiting (per user+IP), analytics event recorder, Wave 1 security review.

Partially Implemented Modules:
Workspace (tasks, notes, goals, focus, progress); Gamification (XP, streaks, badges, challenges, leaderboards); Community (creator area, review workflow, moderation, ratings, reports, creator card); Feedback. Not started: admin analytics dashboard, dataset export, admin audit/security viewers.

Known Remaining Work:
Finish Community/Feedback tests; analytics aggregates + export; admin tools; Wave 2 docs (API contract, ADR, security review, HANDOFF/CURRENT_STATUS/README/PROJECT_TREE refresh); Wave 3 (all UI, /reset-password page, AI quiz generation, file upload, QA, real-host verification, final package).

Known Test Status:
Not verified in this backup step. From the preceding chat: the last full run was 190 tests, 190 passed (PHP 8.3.6 + MariaDB 10.11.14), after Community/Feedback were wired and before CommunityTest.php existed. CommunityTest.php (4 tests) was then added and, run alone, 2 passed and 2 failed (assertion problems in the tests themselves, not diagnosed). The "165/165" in HANDOFF.md / CURRENT_STATUS.md / README.md is the end-of-Wave-1 number copied from the documents and was NOT re-verified here.

Important Environment Notes:
Target: cPanel, PHP 8.4, MariaDB 11.4 (never run there). Sandbox: PHP 8.3.6, MariaDB 10.11.14; MariaDB stops between tool calls, re-run tests/sandbox-setup.sh and re-export the TEST_DB_* variables. No config/config.php and no secrets are included. _backup_extras/ holds the helper scripts used in the chat (not part of the workspace).

Important Known Issues:
CommunityTest 2 failing tests (see PROJECT_SNAPSHOT.md section 11); stale docs listed in PROJECT_SNAPSHOT.md section 10; owner's quiz HTML never received; no upload feature; residual security risks in docs/SECURITY_REVIEW_WAVE1.md.

Important Files:
PROJECT_SNAPSHOT.md, HANDOFF.md (stale: Wave 1), CURRENT_STATUS.md (stale), app/src/App.php, app/src/Modules/*, database/migrations/001-009, database/dist/aryahub-schema.sql, tests/ (run.php, ApiTestCase.php, sandbox-setup.sh, 15 *Test.php), docs/spec/platform.txt, docs/SECURITY_REVIEW_WAVE1.md, docs/architecture/ADR-0002..0004.

Next Safe Development Action:
Restore, run tests/sandbox-setup.sh and php tests/run.php to re-establish the baseline, then fix the two CommunityTest assertions and continue Wave 2 as listed in PROJECT_SNAPSHOT.md section 15.
