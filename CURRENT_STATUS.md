# CURRENT STATUS

| | |
|---|---|
| **Overall completion estimate** | **~35 %** (P0 backend done and tested; P0 frontend and all of P1/P2 not started) |
| **Current wave** | **Wave 1 - Core Product: backend complete.** The only Wave 1 item left outside the backend is the UI (Wave 3) |
| **Last completed milestone** | Wave 1 hardening: Academic tests, rate-limit/NAT fix, nullable PATCH, 400-not-500, timer contract, security review |
| **Next action** | Owner command to start Wave 2 (workspace, gamification, community, admin extras, analytics aggregates) |
| **Tests status** | **165 / 165 passing** (PHP 8.3.6 + MariaDB 10.11.14, sandbox). Never run on PHP 8.4 / MariaDB 11.4 / cPanel |
| **Deployment status** | Not deployed. Deployment doc covers Wave 1 config keys and migration 008 |
| **Known blockers** | (1) Owner's quiz HTML never provided. (2) No file upload yet. (3) Real-host unknowns (PHP 8.4, MariaDB 11.4, `.htaccess`, `mail()`, trigger privilege) |

## What works today (API only, no UI)
Register/login (invite code) - sessions/devices/password reset - roles + first admin - subjects/topics/assignments/exams/resources with group visibility - dashboard - official quiz authoring (JSON import/export, validate, preview, draft, publish, archive) - student attempts with server-side scoring, timer, limits, resume, results - audit + security events - analytics events for auth/learning/quiz - per-user rate limits that tolerate a class behind one NAT address.

## Not built yet
Frontend/UI (including `/reset-password`) - workspace - community + moderation - gamification - admin analytics/feedback/export/audit viewer - file uploads - AI quiz generation - final QA/package.

## Where to read more
`HANDOFF.md` - `PROJECT_TREE.txt` - `docs/SECURITY_REVIEW_WAVE1.md` - `docs/architecture/` (ADR-0002..0004) - `docs/deployment/README.md` - `docs/testing/README.md`.
