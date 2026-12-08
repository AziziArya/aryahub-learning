# AryaHub Learning

> **Current state: `CLAUDE.md` and `git log`.** `CURRENT_STATUS.md`, `HANDOFF.md` and `PROJECT_TREE.txt` are out of date.

Product spec: `docs/spec/platform.txt` and `docs/spec/BUILD_INSTRUCTIONS.md`.
Target: **cPanel shared hosting, PHP 8.4 + MariaDB 11.4 + HTML/CSS/JS.** No Node.js, SSH, Docker, Redis or Composer at runtime.

## Status (0.8.1)
| Area | State |
|---|---|
| Foundation, authentication, one active device per student | Implemented |
| Academic content, quiz engine, workspace, community, gamification | Implemented |
| Admin pages, analytics overview, dataset export | Implemented |
| Persian frontend, design system (`docs/DESIGN_SYSTEM.md`) | Implemented; some pages are proposals awaiting approval |
| Installable web app, offline queue for tasks and notes | Implemented |
| Fill-blank, matching, ordering; quiz import from a chatbot (`docs/quiz-format.md`) | Implemented (the site calls no AI service) |
| Review notebook, flashcards, planner, study groups, weekly challenge, search | Implemented; need migrations 012-016 |
| Dark theme, "my data", admin status and learning views | Implemented |
| Admin content forms, file attachments (migration 017), bulk import, bulk changes | Implemented |
| Study room, stage A: five clock faces, focus rhythms, opening and closing ritual (migration 018) | Implemented; sound, full screen and wake lock not checked on a real device |
| Study room, stage B: six drawn scenes, generated sound mixer, study garden (migration 019) | Implemented; sound and smoothness not checked on a real device |
| Study room, stage C: daily missions, level rewards, shielded streak, statistics and year map, anonymous "studying together" (migration 020), week picture | Implemented; not checked on a real device or the host |
| Quick add of a task, goal or note (workspace overview and study room) | Implemented; not checked on a real phone |
| Permanent deletion of quizzes, assignments, exams, resources and unused subjects (administrator) | Implemented; not checked on the host |
| AI generation inside the site, two-step sign-in | Not started |
| Deployment | 0.6.0 deployed by the owner; 0.7.0 and 0.8.0 **not deployed or verified on the host** |

Tests, local run for 0.8.1: 392 tests, 391 passed, 0 failed, 1 skipped, on PHP 8.3.37 and 8.4.28; `node --test tests/js/*.mjs` 25 passed (not part of CI). CI for 0.8.1: not run yet.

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
