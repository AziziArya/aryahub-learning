# Project Handoff

*Written at a checkpoint, immediately before opening a new chat. Everything below was verified against the real workspace at that moment (tests run, files counted, routes dumped from the live router). If a statement here conflicts with the code, trust the code and fix this file.*

## Current State

**AryaHub Learning**: student learning platform + learning-analytics data source. Target: **cPanel shared hosting, PHP 8.4 + MariaDB 11.4, plain HTML/CSS/JS, no Node/SSH/Docker/Redis/Composer.** Domain `aryahub.ir`. The owner has ~2.5 days total; priorities: P0 auth+learning+quiz engine+core frontend+DB integrity, P1 workspace/community/gamification/admin, P2 analytics/AI/polish.

- **Backend core is done and tested**: foundation, auth, academic content, quiz engine. **165/165 tests pass** (PHP 8.3.6 + MariaDB 10.11.14 in the sandbox; never run on PHP 8.4 / MariaDB 11.4 / real cPanel).
- **Wave 1 backend is complete** (Academic tests, hardening fixes, security review `docs/SECURITY_REVIEW_WAVE1.md`, ADR-0004, docs refreshed). Waiting for the owner's command to start Wave 2.
- **Frontend: none** (only a foundation home page, error page, `/setup` page and `foundation.css`).
- **Waves 2 and 3: not started** (database tables for most of Wave 2 already exist; no code uses them yet).
- **No ZIP rule**: the owner wants no ZIPs except on explicit request or the final delivery. This checkpoint ZIP was explicitly requested.

## Workflow rules from the owner (binding)
1. Work in 3 Waves, not tiny stages. Do not stop for approval between sub-steps.
2. After each Wave: run tests, syntax checks, a critical security review, give a precise summary + real blockers, then **stop and wait** for the owner's command. No ZIP.
3. Do not redesign the Stage 2 architecture unless a real blocker appears. Functionality before polish. Backlog anything non-MVP. Keep docs brief but sufficient. Do not write tests for trivial getters.
4. Never fake things: no fake AI completions (AI must be config-driven), no placeholder claimed as done.
5. Design must be independent (no imitation of Notion/Linear/Discord/Duolingo/generic SaaS/glassmorphism); responsive; accessible.
6. The database `aryahubi_comments` must never be touched (Config refuses that name). The owner created a NEW database + user for this app. No real secrets are ever in the repo/ZIP.
7. Owner communicates in Persian; reports to the owner should be in Persian unless asked otherwise (code, docs and identifiers are English).

## Completed Work
- **Stage 1**: audit of the earlier Node/SQLite prototype (kept in `reference/node-prototype/` as an executable spec, not deployed), ADR-0002 (hosting decision), migration plan.
- **Stage 2 foundation** (owner-approved, do not rework): config loader with production guards, lazy mysqli layer, migration runner + `/setup` web runner + phpMyAdmin dump, HTTP kernel (default-deny auth, CSRF origin check, rate limiting, security headers, JSON/HTML errors), validator, view/escaping, tests infrastructure.
- **Wave 1 so far**:
  - **Auth** (complete, 19 tests): register (invite code), login/logout, DB sessions (idle 14d / absolute 60d), device policy, password change, password reset (single-use, 60 min), profile, session list/revoke, roles, first admin (`/setup/admin` and `bin/create-admin.php`), audit log + security events, signup/login/logout analytics events, per-account login throttle, Argon2id (bcrypt-sha256 fallback).
  - **Academic** (implemented, smoke-tested by hand, **no automated tests**): subjects/topics, assignments (self-reported completion), exams, resources (links/text), links between them, student visibility rules, dashboard, admin CRUD + link management, audit.
  - **Quiz engine** (complete, 36 tests incl. 11 pure-logic): JSON definition schema v1 + validator, import/export, preview, draft -> publish -> immutable versions, attempts (start/resume, save answers, submit idempotent, abandon), server-side scoring (`Scorer`), timer with 5 s grace and auto-finalise, attempt limits, shuffle, answer-reveal setting, question-level events, `onSubmitted` hook for XP.

## Partially Completed Work
- **Academic module**: complete, 17 automated tests (`tests/AcademicTest.php`).
- **Docs are stale** (see Known Problems).
- **Wave 1 security review**: not yet done (owner requires it before reporting).

## Known Problems
1. (resolved) Academic tests written.
2. (resolved in this checkpoint) Docs refreshed. Previously stale: `README.md` status table (now refreshed in this checkpoint, but still says nothing about Wave 2/3 details), `docs/testing/README.md` (suite table refreshed; counts verified), `docs/deployment/README.md` (describes the Stage 2 foundation; does **not** yet document the new config keys `registration_invite_code`, `default_group_name`, `max_recognized_devices`, `session_*`, `password`, `mail`, nor the first-admin step; a short "Wave 1 additions" note was added in this checkpoint), `docs/analytics/events.md` (Node-era text), `docs/architecture/open-decisions.md`.
3. No ADR yet for Wave 1 decisions (list them in the new ADR-0004: see "Decisions made in Wave 1" below).
4. (resolved) `_stage3_candidates/` deleted.
5. **The owner's existing quiz HTML was never provided** (asked 3 times; it is not anywhere in the workspace). The quiz interaction model was built from `platform.txt` s.47-51. Ask once more at the next report; do not block on it.
6. Resources: only `link` and `text` content works. File upload (`storage_reference`, `storage/uploads`) is **not implemented**; non-text resources must have an `externalUrl`. Planned for Wave 2 admin.
7. `NativeMailer` (PHP `mail()`) has never run on a real host; deliverability needs SPF/DKIM on aryahub.ir. Dev/test uses the log mailer / `FakeMailer`.
8. Nothing has been run on PHP 8.4, MariaDB 11.4, Apache/LiteSpeed `.htaccess`, or the real cPanel.
9. Integrity triggers are optional on shared hosts; the application-level guard (`QuizService::assertDraft`) is the always-on layer. Tested both ways (triggers enabled here; simulated denied-privilege host in Stage 2).

## Last Interrupted Operation
**There was no half-written file.** The last operations, in order, were: (1) `tests/QuizEngineTest.php` written and brought to 25/25 passing after setting `JSON_PRESERVE_ZERO_FRACTION` in `Response::json` and fixing three test expectations; (2) full suite 139/139; (3) this checkpoint audit. The audit found: all 71 PHP files lint clean, no TODO/FIXME markers, all 63 routes wired, `templates/setup.php` fully rewritten (including the first-admin form, render verified), `config/config.example.php`, `bin/create-admin.php`, `bin/cron.php` complete and exercised (migrate, create-admin, cron all ran successfully against a temp config).
**The next planned step that had NOT started**: write `tests/AcademicTest.php`, then docs refresh + ADR-0004, then the Wave 1 security review and report.

## Database / Migrations
- 8 files in `database/migrations/`: `001_identity` ... `006_runtime`, `007_integrity_triggers.optional`, `008_attempt_timed_out`. Wave 1 added **008_attempt_timed_out** (`quiz_attempts.timed_out`). 43 domain tables + `schema_migrations` + `schema_features` = 45.
- Conventions: statements separated by a line `-- @@`; `{{T}}` expands to `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`; UUID columns use MariaDB's native `UUID` type; times are `DATETIME(3)` UTC; ENUMs under strict mode; checksums stored (never edit an applied migration: add a new numbered file).
- After ANY migration change: `php bin/build-schema-dump.php` (regenerates `database/dist/aryahub-schema.sql`; a test fails if it is stale).
- Tables that exist but no code uses yet: tasks, notes, note_links, goals, focus_sessions, xp_events, badges, user_badges, user_streaks, challenges, challenge_participations, feedback, quiz_ratings, quiz_reports, user_groups beyond the default group.
- Integrity rules proven by `SchemaTest`: FKs, one open attempt per (user, version) via generated `open_flag`, one live focus session via `live_flag`, submitted attempts need score, ratings unique, XP/event idempotency keys unique, published versions immutable (triggers).

## Authentication
`app/src/Modules/Auth/`: `AuthService` (all rules), `AuthController`, `DeviceService`, `DbSessionResolver`, mailers (`Mailer` interface, `LogMailer`, `NativeMailer`). Password hashing in `app/src/Security/Passwords.php`. Cookies (`ah_session`, `ah_device`; `__Host-` prefix in production) via `Security/Cookies`. Rules: invite code required when configured; indistinguishable login failures with dummy-hash timing; 10 failures/15 min per account -> 429; device cookie hashed, 2 recognised devices then flagged (never blocked; only admin revocation blocks); suspended/disabled accounts and revoked devices lose sessions immediately; role read from DB on every request; unknown JSON fields rejected (no mass assignment).

## Academic Content
`app/src/Modules/Academic/`: `AcademicService` (student reads/state/dashboard), `AcademicController`, `ContentAdminController` (one declarative spec drives admin CRUD for subjects, topics, assignments, exams, resources, plus `links`). Visibility: published AND (visibility=platform OR group_id NULL OR user in group). Assignment state is derived per student (`completed|overdue|upcoming|in_progress|available`), never stored as one field. Resource URLs must be http(s). Dates are ISO-8601 in/out.

## Quiz Engine
`app/src/Modules/Quiz/`: `QuizSchema` (pure validator/normaliser, definition format documented in the file header), `Scorer` (the only grader), `QuizService` (authoring/versioning/export), `AttemptService` (student lifecycle), `QuizController`, `QuizAdminController`. Storage: `quiz_versions.settings` JSON = `{"settings": {...}, "meta": {"difficulty":..., "estimated_duration_minutes":...}}`; `questions.metadata` = `{"key": "<author id>", "case_sensitive": bool}`; true/false = two options "True"/"False"; short answers = options with `is_correct=1`.

## Admin
Done: users (list/search/patch role+status, self-lockout guard), devices (list/patch recognise/revoke), academic CRUD + links, quiz authoring (validate, create, list, show, export, preview, save draft, publish, archive), audit log writing. **Not done**: audit/security-event viewer endpoints, feedback, moderation, analytics, export, file upload, any admin UI.

## Frontend
None. Existing: `templates/{layout,home,error,setup}.php`, `public/assets/foundation.css` (foundation-only styling), `public/index.php`. All real UI is Wave 3. The server renders HTML only via `View` (escape-by-default, `$e()`); API is JSON under `/api/*`. CSP forbids inline scripts/styles: JS/CSS must be separate files under `public/assets/`. Frontend must call the JSON API with `fetch` (same origin, cookies), send `Content-Type: application/json`.

## Analytics
`EventRecorder` + closed taxonomy (30 names, `EventRecorder::EVENTS`). Emitted today: `signup_completed, login_completed, logout_completed, assignment_viewed/started/completed, exam_viewed, resource_viewed, quiz_viewed/started, question_answered, quiz_submitted, quiz_abandoned, quiz_reviewed`. Idempotency keys used: `quiz_started:{attempt}`, `question_answered:{attempt}:{question}`, `quiz_submitted:{attempt}`, `quiz_abandoned:{attempt}`, `quiz_reviewed:{attempt}`, `assignment_started|completed:{user}:{assignment}`. Not built: aggregation, admin analytics, export, pseudonymous export (use `users.analytics_id`).

## Workspace
Not started (tables `tasks`, `notes`, `note_links`, `goals`, `focus_sessions` exist with constraints). Rules to honour: focus time = explicit sessions only; one live session per user (DB-enforced); task completed <=> `completed_at` set.

## Community
Not started. Hooks ready: `QuizService::create($actor, 'community', ..., visibility)`, `QuizService::assertCanManage` (owner or admin; non-admins cannot touch official), `AttemptService::visibleQuiz/listFor` already include community quizzes with `visibility='public'` and status `published`. Missing: creator routes, `pending_review` workflow, moderation, ratings, reports, creator attribution in responses.

## Gamification
Not started. Hook ready: `AttemptService::onSubmitted(callable)` runs inside the submit transaction exactly once per attempt. XP ledger table has UNIQUE `idempotency_key` (use e.g. `quiz_completed:{attemptId}`). Server-authoritative only; anti-abuse rules in `platform.txt` s.137-142, BUILD s.22.

## AI
Not started. Requirement: Generate -> Validate (`QuizSchema::validate`) -> Preview -> Edit -> Save draft -> Publish; AI output untrusted; no provider dependency unless documented; **no fake completions** (if no API key, the feature reports "not configured").

## Tests
`php tests/run.php [Filter]`: zero-dependency runner, **139 tests, all passing**: Migration 9, Schema 17, Database 13, Validator 7, Http 18, Security 12, Setup 8, Auth 19, QuizLogic 11, QuizEngine 25. Requires env vars `TEST_DB_HOST TEST_DB_NAME TEST_SCRATCH_DB TEST_DB_USER TEST_DB_PASS` pointing at two EMPTY databases whose names contain "test" (the suite DROPS all their tables; it refuses otherwise). PHP warnings/notices/deprecations are failures. Helpers: `tests/ApiTestCase.php` (`Client` with cookie jar + IP, `student()`, `admin()`, `sampleQuiz()`, `publishQuiz()`, `json($response, $status)`, `FakeMailer`), `Harness::kernel()/req()` in `tests/bootstrap.php`, `Env`. Mutation checks were done by hand in Stage 2 (security-critical behaviours each break a test).
**Restoring the sandbox in a new chat**: run `bash tests/sandbox-setup.sh` (installs php-cli/php-mysql/php-mbstring/mariadb-server, starts MariaDB, creates two test DBs and a throwaway user with a random password, prints the exports).

## Security
Implemented and tested: default-deny routing (public routes pinned by a test: `App::PUBLIC_ROUTES`), admin role enforced in Kernel, server-side authz/ownership (other users' attempts look like 404), CSRF origin + Sec-Fetch-Site check + SameSite=Lax (+ signed token facility `Security/Csrf`, not enforced on JSON API by design), HttpOnly/Secure/`__Host-` cookies, rate limiting (DB table, HMAC of IP), prepared statements only, strict unknown-field rejection, XSS-safe views + CSP without inline, no error leakage (generic 500 + request id), password hashing, reset-token hashing, session-token hashing, no IPs stored, `javascript:` URLs rejected, answer key never sent before submit, server-side scoring, idempotent submit. **Wave 1 security review is still to be done** (checklist in Next Exact Actions).

## Deployment
Not deployed anywhere. `docs/deployment/README.md` has the cPanel procedure (upload layout above `public_html`, `public_html/root.php` pointer, `config/config.php` from the example, `/setup` or phpMyAdmin import of `database/dist/aryahub-schema.sql`, cron `bin/cron.php`, verification checklist, backup). Needs updating for Wave 1 config keys and first-admin step. All "unverified on the real host" assumptions are listed in that file.

## Current Architecture
```
Request -> public/index.php -> App::run -> Kernel
  Kernel: origin check -> router match -> rate limits -> SessionResolver (DB) -> authorization (route option auth: none|user|admin, default user) -> handler -> security headers
  Handlers: Modules/*/Controller (validate input via Http\Validator) -> Service (business rules, transactions) -> Database (mysqli, prepared)
  Errors: HttpException (client-safe) | DatabaseException (logged, generic 500)
App::build($config, ?db, ?logger, ?sessions, ?mailer) is the composition root and the ONLY place routes are registered.
```

## Important Files
- `app/src/App.php` composition root + all routes + `PUBLIC_ROUTES`
- `app/src/Http/Kernel.php`, `Router.php`, `Validator.php` (DSL: type string|int|bool|any, required, trim, lower, min, max, email, regex, enum, uuid, timezone, message)
- `app/src/Database/Database.php` (`all/one/value/exec/raw/transaction`, savepoints), `Migrator.php`
- `app/src/Core/Config.php` (production guards, forbidden DB names), `Clock.php` (freezable time; `parseIso`), `Ids.php` (UUIDv7)
- `app/src/Modules/Quiz/QuizSchema.php` (definition format), `Scorer.php`, `AttemptService.php`, `QuizService.php`
- `app/src/Modules/Auth/AuthService.php`
- `database/migrations/*.sql`, `database/dist/aryahub-schema.sql`
- `config/config.example.php`
- `tests/ApiTestCase.php`, `tests/bootstrap.php`
- `docs/architecture/ADR-0002..0003`, `docs/architecture/migration-plan-node-to-php.md`
- `reference/node-prototype/` (executable spec of rules; not deployed)
- `docs/spec/platform.txt` and `docs/spec/BUILD_INSTRUCTIONS.md` (the product spec and build rules; copies of the Project files, also available in `/mnt/project/` in Claude Projects)

## API surface (dumped from the real router at this checkpoint)
```
GET    /                                                    none
GET    /api/health                                          none
GET    /setup                                               none
POST   /setup                                               none
POST   /setup/admin                                         none
POST   /api/auth/register                                   none
POST   /api/auth/login                                      none
POST   /api/auth/logout                                     none
POST   /api/auth/forgot-password                            none
POST   /api/auth/reset-password                             none
GET    /api/auth/me                                         user
PATCH  /api/me                                              user
POST   /api/auth/change-password                            user
GET    /api/auth/sessions                                   user
DELETE /api/auth/sessions/{id}                              user
GET    /api/dashboard                                       user
GET    /api/subjects                                        user
GET    /api/assignments                                     user
GET    /api/assignments/{id}                                user
PUT    /api/assignments/{id}/state                          user
GET    /api/exams                                           user
GET    /api/exams/{id}                                      user
GET    /api/resources                                       user
GET    /api/resources/{id}                                  user
GET    /api/quizzes                                         user
GET    /api/quizzes/{id}                                    user
GET    /api/quizzes/{id}/attempts                           user
POST   /api/quizzes/{id}/attempts                           user
GET    /api/attempts/{id}                                   user
PUT    /api/attempts/{id}/answers/{qid}                     user
POST   /api/attempts/{id}/submit                            user
GET    /api/attempts/{id}/result                            user
POST   /api/attempts/{id}/abandon                           user
GET    /api/admin/users                                     admin
PATCH  /api/admin/users/{id}                                admin
GET    /api/admin/devices                                   admin
PATCH  /api/admin/devices/{id}                              admin
GET    /api/admin/subjects                                  admin
POST   /api/admin/subjects                                  admin
PATCH  /api/admin/subjects/{id}                             admin
GET    /api/admin/topics                                    admin
POST   /api/admin/topics                                    admin
PATCH  /api/admin/topics/{id}                               admin
GET    /api/admin/assignments                               admin
POST   /api/admin/assignments                               admin
PATCH  /api/admin/assignments/{id}                          admin
PUT    /api/admin/assignments/{id}/links                    admin
GET    /api/admin/exams                                     admin
POST   /api/admin/exams                                     admin
PATCH  /api/admin/exams/{id}                                admin
PUT    /api/admin/exams/{id}/links                          admin
GET    /api/admin/resources                                 admin
POST   /api/admin/resources                                 admin
PATCH  /api/admin/resources/{id}                            admin
POST   /api/admin/quizzes/validate                          admin
POST   /api/admin/quizzes                                   admin
GET    /api/admin/quizzes                                   admin
GET    /api/admin/quizzes/{id}                              admin
GET    /api/admin/quizzes/{id}/versions/{n}/export          admin
GET    /api/admin/quizzes/{id}/versions/{n}/preview         admin
PUT    /api/admin/quizzes/{id}/draft                        admin
POST   /api/admin/quizzes/{id}/publish                      admin
POST   /api/admin/quizzes/{id}/archive                      admin
```
Conventions: JSON in/out; errors `{"error":{"code","message","details?","requestId?"}}`; ids are UUIDv7 strings; times ISO-8601 UTC; unsafe methods need `application/json` bodies; PUT/PATCH/DELETE supported; HEAD mirrors GET.

## Decisions made in Wave 1 (record in ADR-0004)
All questions are all-or-nothing; multiple_choice needs the exact set; short answers normalised (trim, collapse spaces, case-fold unless `case_sensitive`, Arabic/Persian letter variants unified, ZWNJ ignored). Timer: limit stored per version (`time_limit_seconds`), 5 s network grace, on expiry saved answers are scored and the attempt becomes `submitted` (duration = limit, result `timedOut=true`; late answers ignored); `expired` status is unused; cron auto-submits timed-out attempts and abandons attempts open > 2 days. `max_attempts` counts submitted + abandoned attempts across versions. Student only starts the quiz's `current_version_id`. Editing a published quiz creates version N+1; publishing freezes it. Assignment completion is self-reported (platform never claims verification). Registration auto-signs-in and emits only `signup_completed`. Invite code gates registration (empty config = open). GET on a submitted attempt returns its result. Float JSON keeps `.0` (`JSON_PRESERVE_ZERO_FRACTION`).

## Next Exact Actions
**0. Bootstrap (5 min)**: `bash tests/sandbox-setup.sh`, export the printed variables, `php tests/run.php` -> expect `165 tests: 165 passed`. (The sandbox MariaDB can die between tool calls: re-run the setup script.) If the sandbox already has the old helper `dbup`, use it. Do NOT start coding before this is green.
**1. Finish Wave 1**
  1. Write `tests/AcademicTest.php` (extends `ApiTestCase`; port the hand smoke flow and add the "not yet verified" list above: group scoping with a second `user_groups` row + non-member student, draft/archived hidden, `when=past|upcoming|all`, filters, pagination, derived states using `Clock::freeze`, assignment_completed event once, link replacement, admin 403/401 matrix, unknown-field and `javascript:` URL rejection, dashboard shape). Fix any bug the tests expose.
  2. Wave 1 security review: re-read `Kernel`, each Controller for missing `Validator` use, every SQL string for interpolated user input (only table/column names from fixed specs may be interpolated), IDOR checks on every `{id}` route, session fixation (new token on login: yes), cookie flags in production config, reset-token flow, rate limits on expensive/enumerating endpoints (consider limiting `GET /api/resources?q=`), error leakage, mass assignment, response fields (no password hash / analytics_id / device identifiers). Record findings in `docs/SECURITY_REVIEW_WAVE1.md`.
  3. Docs: update `docs/deployment/README.md` (new config keys, first admin via `/setup`, mail driver), `docs/testing/README.md` (new suites), `docs/analytics/events.md` (PHP implementation + emitted events), add `docs/architecture/ADR-0004-wave1-decisions.md` (copy the "Decisions made in Wave 1" section), prune `open-decisions.md`. Delete `_stage3_candidates/`.
  4. Run the full suite + lint; give the owner the Wave 1 report **in Persian**: what was built, tests, security review, blockers (quiz HTML still missing; file upload deferred), then **STOP and wait** for the owner's command. No ZIP.
**2. Wave 2** (only after the owner says to continue), in this order: (a) Workspace API (tasks, notes, goals, focus sessions with pause/resume/finish/cancel and explicit focus time, associations, progress summary) + events; (b) Gamification (XP via `onSubmitted` + task/focus/assignment hooks, badges, streaks derived from activity, challenges, leaderboard with a transparent formula, creator rewards, idempotency keys, abuse tests); (c) Community (creator routes reusing `QuizService`, status flow draft -> pending_review -> published/rejected -> archived, moderation queue, ratings, reports, attribution); (d) Admin extras (audit/security viewer, feedback intake + admin triage, moderation endpoints, analytics summary endpoints, CSV/JSON export using `users.analytics_id`, optional resource file upload with MIME/size/extension checks stored under `storage/uploads` and served through an authenticated endpoint); (e) Analytics aggregates (DAU/WAU, retention, quiz stats, exam-period windows). Add tests for business-critical behaviour only. Then the Wave 2 report, STOP.
**3. Wave 3**: frontend design direction + real UI (vanilla HTML/CSS/JS, external files only, responsive, accessible, independent identity) for: login/register, dashboard, assignments, exams, resources, quiz list, quiz player (autosave via `PUT .../answers/{qid}`, timer from `remainingSeconds`, resume), result/review, workspace/tasks/focus, community, leaderboard, profile, admin; AI quiz generation behind configuration (Generate -> Validate -> Preview -> Edit -> Save -> Publish, never auto-publish, no fake output); QA/security pass; production config doc; final clean ZIP with README, docs, config example, schema SQL.

## Things That Must NOT Be Rebuilt
The Stage 2 foundation (Kernel/Router/Validator/Database/Migrator/Config/View/Csrf/Cookies/RateLimiter), the migrations (add new files only), auth, the quiz engine (`QuizSchema`, `Scorer`, versioning, attempts), the test infrastructure, the cPanel deployment approach (`/setup`, `root.php`, outside-web-root layout), the default-deny routing model. Do not introduce Composer, a framework, Node, or Redis.

## Things That Must Be Verified Before Continuing
1. `php tests/run.php` -> 139/139 (after `tests/sandbox-setup.sh`).
2. `php bin/build-schema-dump.php && git diff --stat database/dist` shows no change (or the staleness test passes).
3. `grep -rn "CHANGE_ME" config/config.example.php` still present and `config/config.php` does NOT exist in the repo.
4. `App::PUBLIC_ROUTES` matches the router (HttpTest enforces it).
5. No `.zip`, `node_modules`, `storage/logs/*`, `public/root.php` in the working tree you intend to package.

## Environment gotchas (learned the hard way)
- The sandbox shell is **dash**: `mkdir -p a/{b,c}` creates a literal `{b,c}` directory. Use explicit paths or `bash -c`.
- `pkill -f "pattern"` can kill your own shell when the pattern appears in the command line: use `pkill -f "[p]attern"` in a command that does not contain the unbracketed text.
- MariaDB started in one tool call may not survive to the next: start it detached each time (`setsid nohup mysqld_safe ... &`), as `tests/sandbox-setup.sh` does.
- Run `php tests/run.php` from the project root, not from `tests/`.
- Dev PHP is 8.3: avoid implicit nullable parameters (`Type $x = null`; deprecated in 8.4); the suite turns deprecations into failures. The `@` operator must be honoured by custom error handlers (`if (!(error_reporting() & $no)) return false;`).
- mysqli returns DECIMAL as strings and INT as ints; JSON columns as strings; UUIDs lowercase strings.
- In tests always reset `Clock::freeze(null)` (ApiTestCase does).

## Wave 1 hardening log (this checkpoint)
Rate limits are per user+IP (anonymous: IP) with a high IP-wide secondary ceiling and a separate autosave bucket (ADR-0004 #10); `Validator` rule `nullable` (explicit null clears, absent = unchanged); resource PATCH validates the merged row (400) and duplicate names give 409; `timed_out` is stored (timer contract in `AttemptService` header and ADR-0004 #3); `GET /api/resources` limited to 60/min. Details and residual risks: `docs/SECURITY_REVIEW_WAVE1.md`.
