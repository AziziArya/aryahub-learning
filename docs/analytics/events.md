# Analytics event taxonomy (V1)

The list is closed and lives in `app/src/Modules/Analytics/EventRecorder.php` (`EventRecorder::EVENTS`, platform.txt s.326). `record()` is called inside the
same transaction as the action it describes, and an unknown name throws. Once shipped, a name's meaning never changes: add a new name instead.
Storage: `analytics_events(id, user_id, session_id, event_name, occurred_at, entity_type, entity_id, metadata, source, application_version, idempotency_key)`.
Every event below is recorded by the server (`source = 'server'`); nothing is recorded from the browser. Failed logins and device flags are **security events**
(`security_events`), not analytics events.

Research exports (B5.1) use `users.analytics_id` and never `user_id`, `session_id` or `idempotency_key`. They keep `entity_id` only for shared content and filter
`metadata` through a per-event whitelist. See [dataset-dictionary.md](dataset-dictionary.md) (dataset `events`).

Content suggestions (0.5.0) record **no** analytics event, so their free text cannot reach an export.

`session` = whether `session_id` is filled. "-" = no entity, no metadata or no idempotency key (each such event is recorded every time).

| Event | Trigger (code) | Entity | Metadata | Session | Idempotency key |
|---|---|---|---|---|---|
| signup_completed | account created (AuthService) | - | - | yes | - |
| login_completed | successful sign-in | - | `deviceNew` (bool) | yes | - |
| logout_completed | session ended by the user | - | - | yes | - |
| assignment_viewed | student opens an assignment | assignment | - | yes | - |
| assignment_started | state set to in_progress or completed | assignment | - | yes | `assignment_started:{user}:{assignment}` |
| assignment_completed | state set to completed (self-reported) | assignment | - | yes | `assignment_completed:{user}:{assignment}` (first completion only) |
| exam_viewed | exam detail opened | exam | - | yes | - |
| resource_viewed | resource detail opened | resource | `type` (resource type) | yes | - |
| quiz_viewed | quiz detail opened | quiz | - | no | - |
| quiz_started | attempt created (not on resume) | quiz | `attemptId` | yes | `quiz_started:{attempt}` |
| question_answered | first save of an answer to a question | question | `attemptId` | yes | `question_answered:{attempt}:{question}` |
| quiz_submitted | server finalises an attempt (also auto-submit by cron) | quiz | `attemptId`, `percentage`, `timedOut`, `durationSeconds` | no | `quiz_submitted:{attempt}` |
| quiz_abandoned | student abandons an attempt | quiz | `attemptId` | yes | `quiz_abandoned:{attempt}` |
| quiz_reviewed | result page opened | quiz | `attemptId` | no | `quiz_reviewed:{attempt}` |
| task_created | task created | task | `sourceType` | no | - |
| task_completed | task completed for the first time | task | `sourceType` | no | `task_completed:{task}` |
| note_created | note created | note | `linked` (number of links) | no | - |
| goal_created | goal created | goal | - | no | - |
| focus_started | focus/break timer started | focus_session | `timerType`, `plannedSeconds` | no | `focus_started:{session}` |
| focus_completed | timer finished as completed | focus_session | `timerType`, `plannedSeconds`, `focusSeconds` | no | `focus_completed:{session}` |
| community_quiz_created | student creates a community quiz | quiz | - | no | - |
| community_quiz_published | moderator approves a version; recorded for the **creator** | quiz | `version` | no | `community_quiz_published:{quiz}:{version}` |
| community_quiz_attempted | someone submits an attempt on a community quiz | quiz | `attemptId` | no | `community_quiz_attempted:{attempt}` |
| challenge_started | student joins a challenge | challenge | - | no | `challenge_started:{challenge}:{user}` |
| challenge_completed | challenge target reached | challenge | - | no | `challenge_completed:{participation}` |
| badge_awarded | badge earned | badge (the badge code) | - | no | `badge_awarded:{user}:{code}` |
| xp_awarded | XP ledger entry written | xp (id = the XP source id) | `amount`, `reason`, `source` | no | `xp_awarded:{xp key}` |
| streak_updated | daily streak changed | - | `current`, `longest` | no | `streak_updated:{user}:{date}:{current}` |
| feedback_submitted | student sends feedback | feedback | `category` | no | - |
| content_reported | student reports a quiz | quiz | `reason` (**free text**, never exported) | no | - |

Notes:
- `timedOut` in `quiz_submitted` follows the timer contract in ADR-0004 (deadline + 5 s grace, inclusive).
- The admin overview (`GET /api/admin/analytics/overview`) does not count these as "activity": `signup_completed`, `login_completed`, `logout_completed`,
  `badge_awarded`, `xp_awarded`, `streak_updated` and `community_quiz_published` (`OverviewService::NOT_ACTIVITY`).
- Idempotency keys embed internal user ids. They exist for deduplication only and are never returned by any API or export.
