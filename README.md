# AryaHub Learning

> **New here? Read `CURRENT_STATUS.md` (1 page) then `HANDOFF.md` (full detail).** `PROJECT_TREE.txt` lists every file.

Product spec: `docs/spec/platform.txt` and `docs/spec/BUILD_INSTRUCTIONS.md`.
Target: **cPanel shared hosting, PHP 8.4 + MariaDB 11.4 + HTML/CSS/JS.** No Node.js, SSH, Docker, Redis or Composer at runtime.

## Status (Wave 1 backend complete; Waves 2-3 not started)
| Area | State |
|---|---|
| Foundation (config, mysqli layer, migrations + `/setup`, HTTP kernel, security) | Done, tested |
| Authentication, sessions, devices, roles, first admin, audit | Done, tested |
| Academic content (subjects, assignments, exams, resources, dashboard, admin CRUD) | Done, tested (17 tests) |
| Quiz engine (JSON schema, versions, attempts, server-side scoring, timer) | Done, tested |
| Workspace, community, gamification, analytics, admin extras | Not started (DB tables exist) |
| Frontend / design, AI quiz generation | Not started |
| Deployment | Documented, **not yet run on the real host** |

Tests: **165 passing** (`php tests/run.php`, see `docs/testing/README.md`).

## Layout
```
app/src/{Core,Database,Http,Security,View,Setup}   foundation
app/src/Modules/{Auth,Admin,Audit,Analytics,Academic,Quiz}   features
app/src/App.php        composition root + every route
public/                web root (index.php, .htaccess, assets/)
config/                config.example.php  (copy to config.php; never commit)
database/migrations/   MariaDB schema; database/dist/aryahub-schema.sql = phpMyAdmin import
templates/ bin/ storage/ tests/ docs/
reference/node-prototype/   earlier Node prototype, kept only as an executable spec (not deployed)
```

## Install on cPanel
`docs/deployment/README.md`.

## Run the tests (developer machine / sandbox)
`bash tests/sandbox-setup.sh` prints the `TEST_DB_*` variables, then `php tests/run.php`.

## Documents
`docs/architecture/` (ADR-0002 hosting, ADR-0003 foundation, migration plan, open decisions) - `docs/database/schema.md` - `docs/testing/README.md` - `docs/deployment/README.md`.
