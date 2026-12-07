# AryaHub Learning

> **Current state: `CLAUDE.md` and `git log`.** `CURRENT_STATUS.md`, `HANDOFF.md` and `PROJECT_TREE.txt` are out of date.

Product spec: `docs/spec/platform.txt` and `docs/spec/BUILD_INSTRUCTIONS.md`.
Target: **cPanel shared hosting, PHP 8.4 + MariaDB 11.4 + HTML/CSS/JS.** No Node.js, SSH, Docker, Redis or Composer at runtime.

## Status (0.6.0)
| Area | State |
|---|---|
| Foundation, authentication, one active device per student | Implemented |
| Academic content, quiz engine, workspace, community, gamification | Implemented |
| Admin pages, analytics overview, dataset export | Implemented |
| Persian frontend, design system (`docs/DESIGN_SYSTEM.md`) | Implemented; some pages are proposals awaiting approval |
| File upload for resources, AI quiz generation | Not started |
| Deployment | 0.5.1 deployed by the owner; 0.6.0 **not deployed or verified on the host** |

Tests, local run for 0.6.0: 327 tests, 326 passed, 0 failed, 1 skipped, on PHP 8.3.37 and 8.4.28. CI for 0.6.0: not run yet.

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
