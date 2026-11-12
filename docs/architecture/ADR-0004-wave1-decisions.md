# ADR-0004: Wave 1 decisions (auth, academic content, quiz engine, rate limiting)

Status: accepted. Builds on ADR-0002 and ADR-0003; no earlier decision was reversed.

| # | Decision | Reason |
|---|---|---|
| 1 | Every question is all-or-nothing; `multiple_choice` needs the exact set of correct options | simple, explainable scoring; partial credit can be added as a new setting |
| 2 | Short answers are normalised (trim, collapse spaces, case-fold unless `case_sensitive`, Arabic/Persian letter variants unified, ZWNJ ignored) | the audience writes Persian |
| 3 | Timer contract: limit stored per version; deadline = start + limit; answers/submits accepted until deadline + 5 s grace, inclusive, millisecond precision; after that the attempt is finalised as `timed_out` (stored in `quiz_attempts.timed_out`, migration 008), only saved answers count, duration = limit. Cron finalises abandoned timed attempts and closes attempts open > 2 days. `expired` status is unused | one explicit rule, testable at the boundary |
| 4 | `max_attempts` counts submitted + abandoned attempts across versions; a student only starts `current_version_id` | no limit bypass by abandoning or by new versions |
| 5 | Editing a published quiz creates version N+1; publishing freezes a version (app guard always, DB triggers when the host allows) | history stays interpretable (BUILD s.48) |
| 6 | Assignment completion is self-reported; the platform never claims verification. State shown to students is derived (`completed/overdue/upcoming/in_progress/available`), never stored as one field. `assignment_started/completed` events are recorded once per user and assignment, even after revert and re-complete | spec s.79; clean analytics |
| 7 | Content visibility = published AND (platform OR ungrouped OR member of the item's group) | multi-class ready without a rewrite |
| 8 | Registration auto-signs-in and emits only `signup_completed`; an invite code gates registration (empty config = open) | pilot protection |
| 9 | Admin CRUD is one declarative spec per entity. `nullable` rule: absent = unchanged, explicit null = clear (only for nullable, non-enum, non-required columns). DB CHECK violations are pre-validated (400), unique-name collisions are 409 | consistent validation, no 500s for caller mistakes |
| 10 | Rate limits: signed-in callers per user+IP, anonymous per IP; autosave has its own per-user bucket and skips the general budget; an IP-wide ceiling (default 3000/min) is a secondary guard. Buckets are HMACs (no IP or user id stored) | a class shares one NAT address |
| 11 | Float JSON keeps `.0` (`JSON_PRESERVE_ZERO_FRACTION`); GET on a submitted attempt returns its result | stable client contract |
