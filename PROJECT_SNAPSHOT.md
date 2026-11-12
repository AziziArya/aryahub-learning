# AryaHub Learning: project snapshot (for a new developer or a new Claude chat)

Written on 2026-11-07 from the real workspace, as a backup/transfer aid. Nothing was run to produce it (no tests, no server).
Where a number comes from an earlier run in the chat that preceded this snapshot, it says so. **The workspace is the source of truth; if this file and the code disagree, trust the code.**

## 1. Project overview
Student learning platform + learning-analytics data source, piloted by one class (~12-15 students), owner/admin = the product creator (Persian speaker; reports to him are in Persian, code/docs in English).
Specification: `docs/spec/platform.txt` (6 parts) and `docs/spec/BUILD_INSTRUCTIONS.md`.
Target host: **cPanel shared hosting, PHP 8.4 + MariaDB 11.4**, plain HTML/CSS/JS, no Node, no SSH, no Docker, no Redis, no Composer. Domain `aryahub.ir`.
Owner rules: never touch the database `aryahubi_comments` (Config refuses it); no real secrets in the repo; **no ZIP unless he asks** (this backup was explicitly requested); stop at wave reports and wait.

## 2. Current architecture
`public/index.php` -> `App::run` -> `Http\Kernel` (origin/CSRF check -> route match -> DB session -> default-deny authorization from the route's `auth` option -> per-user+IP rate limits -> handler -> security headers).
Handlers are controllers (validate with `Http\Validator`, unknown fields rejected) calling services (business rules, transactions) on a thin mysqli wrapper (`Database\Database`, prepared statements only).
`App::build()` is the composition root and the ONLY place routes are registered. `Modules/*` hold the features. Server-authoritative: scoring, XP, badges, challenge progress, publication, ownership.
No Composer or third-party PHP; own PSR-4 autoloader (`app/autoload.php`). Config is `config/config.php` (NOT in the repo; copy `config/config.example.php`).

## 3. Directory structure (real)
```
app/src/{Core,Database,Http,Security,View,Setup}   foundation (Stage 2, approved: do not rework)
app/src/Modules/{Auth,Academic,Quiz,Admin,Audit,Analytics}   Wave 1
app/src/Modules/{Workspace,Gamification,Community,Feedback}   Wave 2 (in progress)
app/src/App.php        composition root + every route
bin/                   migrate.php, create-admin.php, cron.php, build-schema-dump.php, dev-router.php
config/config.example.php     (no config.php exists, by design)
database/migrations/   001..009 (007 is *.optional.sql: triggers)     database/dist/aryahub-schema.sql = phpMyAdmin import (generated)
public/ (index.php, .htaccess, assets/foundation.css)   templates/ (error, home, layout, setup)
tests/                 zero-dependency runner (run.php) + 15 *Test.php + ApiTestCase.php + bootstrap.php + sandbox-setup.sh
docs/                  spec, architecture (ADR-0001..0004), database, deployment, testing, analytics, SECURITY_REVIEW_WAVE1.md
reference/node-prototype/     early Node prototype kept only as an executable spec (not deployed)
storage/               cache, logs, uploads (.gitkeep only)
```
`_stage3_candidates/` no longer exists (deleted in Wave 1; its code was replaced by live modules). `PROJECT_TREE.txt` was generated at the end of Wave 1 and is **stale** (no Wave 2 files, no 008/009).

## 4. Implemented modules (Wave 1 complete; verified by the test run described in section 9)
Foundation; Auth (register with invite code, login/logout, DB sessions, device policy, password change/reset, roles, first admin, profile, audit + security events); Academic (subjects, topics, assignments, exams, resources, links, group visibility, derived states, dashboard, admin CRUD); Quiz engine (JSON schema v1, versions, immutability, attempts, server scoring, timer contract, results, import/export, admin authoring); Admin users/devices; rate limiting per user+IP; analytics event recorder (closed taxonomy); security review document.

## 5. Partially implemented modules (Wave 2, code exists in the workspace)
| Module | Files | State |
|---|---|---|
| Workspace (tasks, notes, goals, focus, progress) | `Modules/Workspace/*` | Implemented, routed, `WorkspaceTest` (12 tests) existed and passed in the last full run |
| Gamification (XP ledger, streaks, badges, challenges, leaderboards, creator rewards hooks) | `Modules/Gamification/*` | Implemented, routed, `GamificationTest` (13 tests) passed in the last full run |
| Community (creator area, review workflow, moderation, ratings, reports, creator card) | `Modules/Community/{CommunityService,CommunityController}.php` | Implemented and routed, **not fully verified**: `CommunityTest` has only 4 tests, 2 failing in the last run (see section 11) |
| Feedback (student submit/list, admin triage) | `Modules/Feedback/FeedbackController.php` | Implemented and routed, **no tests written yet** |
Also changed for Wave 2: `AcademicService` (completion listeners), `AttemptService` (creator + rating in quiz summaries), `AuthService/AuthController` (`showOnLeaderboard` preference), `Config` (`xp()`, `community()`), `bin/cron.php` (focus sweep), `AcademicService::visible()` made public.

## 6. Database / migrations
Nine migration files; `008_attempt_timed_out` (adds `quiz_attempts.timed_out`) and `009_wave2` (adds `quizzes.pending_review_version/review_note/reviewed_by/reviewed_at`, `user_preferences.show_on_leaderboard`, `quiz_reports.resolution_note`). Never edit an applied migration; add a new numbered file; after any migration change run `php bin/build-schema-dump.php` (a test fails if `database/dist/aryahub-schema.sql` is stale; it passed in the last full run, and no migration changed after it).
Conventions: statements separated by a line `-- @@`; `{{T}}` = table options; UUID columns use MariaDB's native UUID type; times are `DATETIME(3)` UTC.
**Gotcha:** comparing a bound parameter to a string literal (`? = 'open'`) fails with "Illegal mix of collations"; build such conditions in PHP (compare columns to parameters instead).
Badge definitions are synced from `BadgeService::CATALOG` into table `badges` at first use (tests truncate the table, so never rely on seeded rows).

## 7. API status
About 103 `$r->add(` call sites in `App.php` (several are inside loops, so the real route count is higher; not dumped in this step). Groups: auth, academic (student), quizzes/attempts (student), admin users/devices/content/quizzes, workspace (`/api/workspace/*`), gamification (`/api/gamification*`, `/api/leaderboard*`, `/api/challenges*`), community (`/api/my/quizzes*`, `/api/quizzes/{id}/rating|reports`, `/api/creators/{id}`, `/api/feedback`), admin Wave 2 (`/api/admin/challenges`, `/badges`, `/moderation/*`, `/reports`, `/feedback`).
Conventions: JSON in/out; errors `{"error":{"code","message","details?","requestId?"}}`; ids are UUIDv7; times ISO-8601 UTC; unsafe methods need `application/json`; routes default to requiring a session. Public routes are pinned in `App::PUBLIC_ROUTES` (a test enforces it; no Wave 2 route is public).
**No Wave 2 API documentation exists yet** (the planned API contract document was not written).

## 8. Frontend status
None beyond the foundation: `public/assets/foundation.css`, templates `error/home/layout/setup`. CSP forbids inline scripts/styles: JS/CSS must be separate files under `public/assets/`. All real UI, the `/reset-password` page (the reset email already links to it) and the design direction review are Wave 3.

## 9. Test infrastructure
`php tests/run.php [Filter]`; needs env vars `TEST_DB_HOST TEST_DB_NAME TEST_SCRATCH_DB TEST_DB_USER TEST_DB_PASS` pointing at two EMPTY databases whose names contain "test" (the suite DROPS their tables). `bash tests/sandbox-setup.sh` installs PHP + MariaDB (Debian/Ubuntu) and prints the exports. PHP warnings/deprecations are failures. Helpers in `tests/ApiTestCase.php` (`student()`, `admin()`, `publishQuiz()`, `takeQuiz()`, `freezeAt()`, `xpOf()`, `Client`).
Sandbox MariaDB can die between tool calls: re-run the setup script before each run. The helper used in the chat, `/tmp/t.sh` (restart DB + run suite), is not part of the workspace; a copy is in this ZIP under `_backup_extras/`.
**Last full-suite result seen in the chat before this backup: 190 tests, 190 passed** (PHP 8.3.6 + MariaDB 10.11.14), run after the Community/Feedback routes were wired and before `CommunityTest.php` was added. Since then only `CommunityTest.php` (4 tests; 2 failing when run alone) was added. **Not verified in this backup step.**
Static test-method counts: Academic 17, Auth 19, Community 4, Database 13, Gamification 13, Http 18, Migration 9, QuizEngine 26, QuizLogic 11, RateLimit 7, Schema 17, Security 12, Setup 8, Validator 8, Workspace 12 (= 194 methods).

## 10. Documentation status
Current as of end of Wave 1: SECURITY_REVIEW_WAVE1, ADR-0004, deployment (Wave 1 keys, migration 008), testing README (165 tests), analytics events (Wave 1 events), open-decisions.
**Stale (still describe the end of Wave 1):** `HANDOFF.md`, `CURRENT_STATUS.md`, `README.md`, `PROJECT_TREE.txt`, `docs/testing/README.md` (no Workspace/Gamification/Community suites), `docs/database/schema.md` (no 009), `docs/analytics/events.md` (Wave 2 events not documented), `docs/deployment/README.md` (config keys `xp`, `community`, migration 009 not mentioned). No ADR for Wave 2 decisions; no Wave 2 security review.

## 11. Known bugs / issues
1. `CommunityTest` (4 tests): `testTheFullWorkflowFromDraftToPublishedWithAttribution` failed on its assertion about the approve response (`array_intersect_key` order; probably a test-side mistake, not diagnosed); `testSpamAndLowQualityAreStoppedBeforeReview` failed because its final assertion is a malformed placeholder (expects an error code on a 400/409 mix; test-side, not diagnosed). The product code those tests exercise has not been confirmed correct or incorrect.
2. Community tests still missing: revision flow (new version while live), reject with note and resubmit, ratings, reports + moderation, creator completion rewards, creator card, metrics anonymity, feedback.
3. Wave 2 areas not started: analytics aggregates and admin analytics dashboard, dataset export (CSV/JSON using `users.analytics_id`), admin audit/security-event viewer, admin dashboard summary, user detail endpoint, Wave 2 docs.
4. Residual Wave 1 risks are listed in `docs/SECURITY_REVIEW_WAVE1.md` (login lockout can lock a victim out; registration reveals existing emails; empty-body POSTs skip the JSON content-type check; `/setup` shows migration error text to a token holder).

## 12. Environment limitations
Tested only on PHP 8.3.6 + MariaDB 10.11.14 in a sandbox. **Never run on PHP 8.4, MariaDB 11.4, the real cPanel, `.htaccess`/LiteSpeed rules, `mail()` deliverability (SPF/DKIM), or with the trigger privilege.** Checklist: `docs/deployment/README.md`. The owner's original quiz HTML was never provided (asked several times; not blocking). Resource file upload is not implemented (links/inline text only).
In this sandbox the shell is `dash` (brace expansion in `mkdir -p a/{b,c}` does not work); `pkill -f` can kill your own shell.

## 13. Exact point where development stopped
Wave 2, mid-Community: routes and services for community/moderation/feedback exist and the previous 190 tests were still green after wiring them; the first `CommunityTest` file was written and run once (2 of 4 failing). The next intended step was to fix those two assertions, then write the rest of the Community/Feedback tests.

## 14. What must NOT be rebuilt
Stage 2 foundation (Kernel, Router, Validator, Database, Migrator, Config, View, Csrf, Cookies, RateLimiter), migrations 001-009 (add new files only), auth, quiz engine (`QuizSchema`, `Scorer`, versioning, attempts), the test infrastructure, the cPanel deployment approach (`/setup`, `root.php` pointer, outside-web-root layout), default-deny routing. Do not introduce Composer, a framework, Node or Redis.

## 15. Recommended next action
In a new sandbox: `bash tests/sandbox-setup.sh`, export the printed variables, run `php tests/run.php` and compare with the 190/190 baseline (194 methods now exist). Then fix/finish `CommunityTest`, write Feedback tests, then the remaining Wave 2 items (analytics + export, admin tools), then update the stale docs and report Wave 2 to the owner (in Persian) and stop for approval.
