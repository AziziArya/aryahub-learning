# Analytics event taxonomy (V1)

Closed list in `app/src/Modules/Analytics/EventRecorder.php` (`EventRecorder::EVENTS`, platform.txt s.326). `record()` is called inside the
same transaction as the action it describes; an unknown name throws. Once shipped, a name's meaning never changes: add a new name instead.
Storage: `analytics_events(id, user_id, session_id, event_name, occurred_at, entity_type, entity_id, metadata, source, application_version, idempotency_key)`.
Exports (not built yet) must use `users.analytics_id`, never `user_id` or email. Failed logins and device flags are **security events**, not analytics.

| Event | Emitted | Trigger | Entity | Idempotency key |
|---|---|---|---|---|
| signup_completed | yes | account created | - | none |
| login_completed | yes | successful sign-in (metadata `deviceNew`) | - | none |
| logout_completed | yes | session ended by the user | - | none |
| assignment_viewed | yes | student opens an assignment | assignment | none (every view) |
| assignment_started | yes | state set to in_progress/completed | assignment | `assignment_started:{user}:{assignment}` |
| assignment_completed | yes | state set to completed (self-reported) | assignment | `assignment_completed:{user}:{assignment}` (first completion only) |
| exam_viewed / resource_viewed | yes | detail opened (resource: metadata `type`) | exam / resource | none |
| quiz_viewed | yes | quiz detail opened | quiz | none |
| quiz_started | yes | attempt created (not on resume) | quiz (metadata `attemptId`) | `quiz_started:{attempt}` |
| question_answered | yes | first save of an answer | question | `question_answered:{attempt}:{question}` |
| quiz_submitted | yes | server finalises an attempt (metadata `percentage`, `timedOut`, `durationSeconds`) | quiz | `quiz_submitted:{attempt}` |
| quiz_abandoned | yes | student abandons | quiz | `quiz_abandoned:{attempt}` |
| quiz_reviewed | yes | result opened | quiz | `quiz_reviewed:{attempt}` |
| task_*, note_created, goal_created, focus_*, community_*, challenge_*, badge_awarded, xp_awarded, streak_updated, feedback_submitted, content_reported | no | arrive with Wave 2 | | |

`timedOut` in `quiz_submitted` follows the timer contract in ADR-0004 (deadline + 5 s grace, inclusive).
