# Wave 1 security review

Scope: auth, sessions/devices, academic content, quiz engine, admin, HTTP kernel, rate limiting.
Method: read every controller/service, grep for interpolated SQL and unvalidated input, and prove behaviour with tests
(`php tests/run.php`, 165 tests at the time of writing; PHP 8.3.6 + MariaDB 10.11.14 only, never PHP 8.4 / MariaDB 11.4 / the real host).
"Fixed" means a regression test fails if the fix is reverted (each was mutation-checked by reintroducing the bug).

## Checklist results

| Area | Result | Evidence |
|---|---|---|
| SQL injection | OK | Prepared statements everywhere. Every SQL string that interpolates a variable uses a table/column name from a fixed internal spec (`ContentAdminController::specs()`, `AcademicService` link tables, `Database` savepoint names). No request value is ever interpolated. |
| Input validation / mass assignment | OK | Each controller validates through `Validator` (unknown fields are rejected). Setup forms are token-gated. Tests: `ValidatorTest`, `AcademicTest::testUnsafeUrlsAndUnknownFieldsAreRejected`, `QuizEngineTest::testClientCannotInjectScoresOrForeignOptions`. |
| Authorization (default-deny, roles) | OK | Routes need a session unless `auth => none`; the public list is pinned by `HttpTest`. Role/status are read from the DB on every request. `AcademicTest::testAdminEndpointsRejectAnonymousAndStudents` covers every academic admin route (401/403) and every student route (401). |
| IDOR | OK | Attempts, sessions and assignment states are scoped to the caller and answer 404 for foreign ids (`QuizEngineTest::testAttemptsBelongToTheirOwnerOnly`, `AuthTest::testSessionsAreListedAndRevokedOnlyByTheirOwner`). Content visibility (draft/archived/group) is enforced server-side (`AcademicTest::testStudentsSeeOnlyPublishedContentInTheirGroups`, `...DraftAndArchived...`). |
| Session handling | OK | New random token per login (no fixation), only its SHA-256 stored, HttpOnly/SameSite=Lax, `__Host-` + Secure in production, idle 14 d / absolute 60 d, revoked on password change/reset/suspension/device revoke. |
| Answer key / scoring | OK | Key never sent before submit; the server is the only grader; submit is idempotent; late answers are ignored. |
| Response fields | OK | No password hash, `analytics_id`, device identifier hash or token hash appears in any response (tests assert the absence for users and devices). |
| Error leakage | OK | Unhandled errors give a generic 500 + request id; details only in `storage/logs`. |
| CSRF | OK (layered) | Origin / `Sec-Fetch-Site` check on unsafe methods + SameSite=Lax + JSON content-type requirement. See residual risk 2. |
| Open redirect / header injection | OK | `Response::redirect` accepts same-site paths only. |
| Privacy | OK | No IPs stored (rate-limit buckets are HMAC digests; test asserts neither the IP nor the user id appears in a bucket). |

## Findings and what was done

| # | Finding | Severity | Status |
|---|---|---|---|
| 1 | **Shared-NAT throttling.** The global unsafe-request limit (120/min) and the autosave limit (300/min) were keyed by IP only. A class behind one school Wi-Fi address would have been rate-limited as one client, breaking quizzes. | High for the pilot | **Fixed.** Signed-in callers are budgeted per user+IP, anonymous callers per IP. A high IP-wide ceiling (`rate_limit_ip_unsafe_per_min`, default 3000) stays as a secondary guard. Autosave has its own per-user bucket (300/min) and does not consume the general budget. Register 10→30/min and login 20→60/min per IP for the same reason (the invite code and the per-account throttle are the real gates). Tests: `RateLimitTest` (7). |
| 2 | **`GET /api/resources?q=` unthrottled** (LIKE search). | Low | **Fixed.** 60/min per user. |
| 3 | **Explicit `null` could not clear a field.** `Validator` treated null as absent, so an admin could never remove a due date or topic. | Medium (functional) | **Fixed.** Rule key `nullable`; absent still means "unchanged", null on a nullable field means "clear", `required` wins. Tests: `ValidatorTest`, `AcademicTest::testExplicitNull...`. |
| 4 | **500 instead of 400** when a resource change would violate the DB CHECK (non-text resource without a link). Same class of bug: duplicate subject/topic names returned 500. | Medium (robustness, noisy logs) | **Fixed.** The merged row is validated before the write; unique-name collisions answer 409 `ALREADY_EXISTS`. Tests: `testInvalidResourceChangesAreA400NotA500`, `testDuplicateNamesAreAConflictNotAServerError`. |
| 5 | **`timedOut` mislabelled.** It was inferred from `duration >= limit`, so a submission made exactly at the limit (or inside the 5 s grace) was reported as timed out; the deadline check also truncated to whole seconds. | Medium (data quality for analytics) | **Fixed.** Migration `008_attempt_timed_out` stores the reason. Contract: on time up to deadline + 5 s INCLUSIVE at millisecond precision; later = timed out, only saved answers count, duration = limit. Test: `QuizEngineTest::testTimedOutMeans...` (7 boundary cases). |
| 6 | `javascript:` / `data:` links | n/a | Already rejected (only http/https). Now covered by a test with 11 hostile values on create and patch, including text-type resources. |

## Residual risks (accepted or deferred)

1. **Per-account login lockout can be used to lock a victim out for 15 minutes** (10 failures). Accepted for a small trusted class (also in open-decisions).
2. **Empty-body POSTs skip the JSON content-type check** (`Request::json()` returns `[]` for an empty body), e.g. `POST /api/attempts/{id}/abandon`. Cross-site forgery is still blocked by SameSite=Lax, the Origin check and `Sec-Fetch-Site`; no state-changing route is safe merely because of this. Revisit if a CSRF token is introduced for the frontend.
3. **Registration reveals whether an email is registered** (409). Accepted: registration is invite-gated; password reset does not reveal it.
4. **`/setup` shows migration exception text** to someone holding the setup token. No credentials are included (verified by `SetupTest`), and the page is off once `setup_token` is empty. Turn it off after install.
5. **Password-reset links point to `/reset-password`, which has no page yet** (the API `POST /api/auth/reset-password` works). Wave 3 frontend.
6. **Unverified on the real host:** `.htaccess` deny rules, header behaviour under LiteSpeed, `mail()` deliverability (SPF/DKIM), PHP 8.4 and MariaDB 11.4. Checklist in `docs/deployment/README.md`.
7. ~~A second login does not revoke the previous session.~~ Changed in 0.5.1: see "One active device per student" below.
8. **No file upload exists**, so upload validation is not yet reviewable. Planned for Wave 2.

Not reviewed because not built: workspace, community, gamification, export, AI generation (Wave 2/3).

## One active device per student (0.5.1)
- A successful sign-in by a **student** closes every other live session of that account, in the same transaction that creates the new one.
  The account row is locked first, so simultaneous sign-ins run one after another and exactly one session remains. Administrators are not limited.
- A closed device gets `401 SESSION_REPLACED` (not `UNAUTHENTICATED`) on its next request and the page says why. The rule is also written on the sign-in and registration pages.
- Security event: `session_revoked` with `{"reason":"replaced","sessionId":…}`; no e-mail, no IP. No migration. The reason can be told as long as the old session row exists (cron deletes revoked sessions after 7 days).
- Unchanged: the device policy (a third device is flagged, only an admin revocation blocks) and the failed-sign-in throttle. A refused or failed sign-in closes nothing.
- Limits: sessions that exist when the code is uploaded stay until the student next signs in; so do the sessions of an admin who is later made a student.
  This is not proof against sharing a password: two people can still take turns.
