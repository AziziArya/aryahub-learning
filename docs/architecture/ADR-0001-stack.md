# ADR-0001: Technology stack

Status: **superseded by ADR-0002** (hosting turned out to be PHP/MariaDB shared hosting). Kept as history.

## Context
`platform.txt` asks for a production-oriented app for a ~15 student pilot, deployable
without complex infrastructure, with a relational database, server-authoritative
security, and exportable analytics data. The hosting provider is unknown. The
development sandbox has Node 22 and no PHP or database servers.

## Decision
| Concern | Choice | Why |
|---|---|---|
| Runtime | Node.js >= 22.18 | Runs TypeScript natively (type stripping), built-in test runner, `--env-file`. No build step for the server. |
| Language | TypeScript (erasable syntax only) | Type safety for scoring/auth logic; `tsc --noEmit` is the checker. |
| HTTP | Fastify 5 | Fast, first-class cookie/helmet/rate-limit plugins, `inject()` for tests. |
| Database | SQLite (better-sqlite3), WAL mode | Zero-ops, transactional, FK + CHECK + trigger support, one file to back up. Right-sized for 15 users and fine for hundreds. |
| Validation | zod | One schema per request; reused later for the quiz-JSON validator. |
| Passwords | scrypt (node:crypto) | Memory-hard, no native dependency. Parameters stored per hash so they can be raised later. |
| Sessions | Opaque random token in an httpOnly cookie; SHA-256 hash stored server-side | Revocable, device-aware, nothing sensitive in the cookie. |
| IDs | UUIDv7 | Non-sequential for public exposure, time-ordered for index locality (spec s.101). |
| Migrations | Plain SQL files + small runner with checksums | No ORM lock-in; every schema change is a reviewable file (spec s.161). |
| Tests | node:test + Fastify inject | No extra dependency. |
| Frontend (next milestones) | React + Vite SPA served by the same Node process | One deployable unit; matches the SPA-style route map in Part 2. Not started yet. |

## Consequences
- Needs a Node >= 22.18 host with a persistent disk (VPS, Fly.io, Railway, Render with disk, ...).
  **Classic PHP-only shared hosting cannot run this.**
- SQLite allows one writer and one app instance. Fine for the pilot. If the platform outgrows it,
  the service/repository split lets us move to PostgreSQL; the SQL is deliberately conventional.
- `better-sqlite3` bundles prebuilt binaries (linux/macOS/Windows, x64+arm64, glibc+musl), so no compiler is needed. The repo `.npmrc` sets `ignore-scripts=true` because npm would otherwise try a from-source build; found by testing a clean install.

## Alternatives considered
- Laravel/PHP + MySQL: best for cheap shared hosting, but the sandbox cannot run or verify it, so I would
  be shipping unverified code. Rejected for that reason, not on merit.
- Next.js + Postgres: more moving parts (managed DB) than the pilot justifies.
- Supabase/Firebase: would move authorization into row-level policies that I cannot test here.
