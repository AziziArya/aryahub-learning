# Learning Analytics datasets (B5.1, D1, D3, D4)

Pseudonymous exports for data science and machine learning. Built by `app/src/Modules/Analytics/DatasetExporter.php`; the column lists below match
`DatasetExporter::COLUMNS` exactly, in order (a test pins this). Admin UI: **مدیریت › خروجی داده** (`#/admin/export`).

## Request
`GET /api/admin/export/{dataset}?from=&to=&format=csv|json&bom=0|1`
- **Admins only.** Anonymous requests get 401, other users 403. At most **10 exports per hour** per admin (429 with `Retry-After`).
- `from`, `to`: ISO-8601 date-times. Offsets are converted to UTC. The window is **half-open `[from, to)`** and **at most 90 days** wide.
  Without them you get the last 30 whole UTC days (`to` = next midnight UTC).
- `format`: `csv` (default) or `json`. `bom=1` adds a UTF-8 byte-order mark so Excel opens Persian text correctly. It is CSV only and off by default.
- **Limits:** at most **100,000 rows** per export. Larger exports are refused **before** anything is sent, with
  `422 EXPORT_TOO_LARGE`; choose a shorter window. Rows are read from the database in chunks of 2,000. The file is built completely (in memory up to 2 MiB, then a temporary file) and only then sent.
- Errors: `400 VALIDATION_ERROR` (unknown parameter, bad date, `to <= from`, more than 90 days, `bom=1` with JSON), `404 NOT_FOUND` (unknown dataset) and
  `409 MIGRATION_PENDING` (`answer_events` before database migration 010 has run; see `docs/deployment/migration-010.md`).
- Every accepted export is written to the audit log: action `dataset.exported`, entity `dataset` / `{dataset}`, metadata `from`, `to`, `format`, `rows`,
  and the admin as actor. The data itself is never stored there. The record is written before the file is built, so a failed or interrupted download is still logged.
- File name: `aryahub-{dataset}-{from date}_{to date}.{csv|json}`. The response header `X-Export-Rows` carries the row count.
- The response carries the exact `Content-Length`, with `Content-Encoding: identity` and `Cache-Control: no-store, no-transform`; `public/.htaccess` switches
  server compression off for this path. Reason (0.5.2): on the host every export arrived as `200` + `Content-Encoding: gzip` with an empty body. The cause is
  **not confirmed**, and the fix is **unverified on the host**. An error while building the file is now a normal `500` JSON error, logged with its request id.
- **Check every file for completeness before analysis.** If the connection stops part-way, the file is shorter.
  - Compare the file's data rows with the `X-Export-Rows` header, or with the `rows` value of the matching `dataset.exported` audit row (admin › گزارش‌ها).
  - CSV: data rows = lines − 1 (the header). JSON: `rows` must have `rowCount` entries, and a cut-off JSON file does not parse at all.
  - If the counts differ, discard the file and export again.

## Format
- **CSV:** RFC 4180, UTF-8, comma separator, CRLF line ends, one header row with the column names below. Empty cell = null.
  Booleans are `1`/`0`. *CSV-injection guard:* a text cell that starts with `=`, `+`, `-`, `@`, tab or CR gets a leading `'`. Plain numbers such as `-5`
  are left alone.
- **JSON:** `{"dataset", "from", "to", "rowCount", "columns": [...], "rows": [{column: value}, ...]}`. Numbers and booleans are typed and null is `null`.
  `events.metadata` is a JSON **string** in both formats, so the two formats carry identical values.
- Times are ISO-8601 UTC with milliseconds (`2026-05-10T10:00:00.000Z`). Ids are Latin UUIDs, except that a badge's `entity_id` is its code.
- Row order: by the dataset's time column, then by id. `workspace_daily` is ordered by date, then `analytics_id`.

## Who is included
Only users with role **`student`** and account status **`active`** or **`suspended`**:
- **Administrators** are never exported. A user who was a student and is now an admin is left out with all of their history.
- **suspended** students are kept. Suspension is a temporary moderation state, and dropping them would bias the data.
- **disabled** students are left out completely. This is the closest the platform has to a closed account or a withdrawal.
- **pending** accounts are left out: they have not started.
- Rows whose `user_id` is null are left out.

## Deleted accounts
An admin can delete a student account completely (Admin > Users > the user > "حذف کامل"). From that moment the student is in **no** dataset: their attempts,
answers, answer history, events, XP and workspace rows are deleted, and the `analytics_id` they had no longer belongs to anyone. Files you exported **before**
the deletion still contain that `analytics_id`; the platform cannot take it back, so remove those rows yourself when a deletion request has to cover them.
Two side effects on other students' data: the attempts of the deleted account disappear from `quiz_attempts`, `quiz_answers`, `answer_events` and `events`,
so quiz means, completion counts and anything derived from them (for example a creator's score and a quiz's average rating) can change a little between two exports.
Quizzes the deleted account made and others used stay in `items`; their creator is shown as "حساب حذف‌شده": the account row is anonymised (new analytics id, reserved e-mail), disabled and never exported.

## Privacy rules
- The only person key is `users.analytics_id`, a random UUID that is separate from the internal `users.id`. Use it to join the datasets.
- Never exported: `users.id`, name, email, password data, IP, device, session, `avatar_ref`, user preferences, group membership, and every free text:
  task/goal/note titles and bodies, feedback, report reasons, quiz-rating comments, short-answer text (`quiz_answers.answer_value` is only read to list
  chosen option ids), and idempotency keys (they embed user ids).
- `items` and `answer_events` carry ids, codes and numbers only: no question, option or answer text. `correct_option_ids` is the answer key as
  option ids; it says nothing without the quiz itself, but treat an `items` file like the quiz content.
- `entity_id` (events) and `source_id` (xp) are kept only for **shared content**: quiz, question, assignment, exam, resource, badge, challenge.
  For a student's private records (task, note, goal, focus session, feedback) they are blank.
- **Indirect identification (residual risk):** exact timestamps plus a small class can let someone who knows the students guess who an `analytics_id` is.
  For example, "the only student who logged in at 07:12 on Saturday". For that reason sign-up is reduced to a month and group membership is not exported.
  Activity times stay exact because they are the research signal. Before sharing a file **outside** the school, treat it as personal data: share it only
  under an agreement, and consider dropping rare rows or coarsening times. Admins can already see the identified data in the app; the export does not
  give them more.

## Datasets

### `students`
Roster: eligible students who had signed up **before `to`**. `from` is not used.

| Column | Type | Meaning | Source |
|---|---|---|---|
| analytics_id | uuid | pseudonymous student key | `users.analytics_id` |
| signup_month | string `YYYY-MM` | month of sign-up (UTC), deliberately coarse | `users.created_at` |

### `quiz_attempts`
One row per attempt **started** in the window. Every attempt status is included.

| Column | Type | Meaning | Source |
|---|---|---|---|
| attempt_id | uuid | attempt key (joins `quiz_answers`) | `quiz_attempts.id` |
| analytics_id | uuid | student | `users.analytics_id` |
| quiz_id | uuid | quiz | `quiz_versions.quiz_id` |
| quiz_version_id | uuid | exact version taken | `quiz_attempts.quiz_version_id` |
| quiz_type | `official`/`community` | who made the quiz | `quizzes.quiz_type` |
| status | `in_progress`/`submitted`/`abandoned`/`expired` | state now | `quiz_attempts.status` |
| started_at | time | start | `quiz_attempts.started_at` |
| submitted_at | time or null | submission (null unless submitted) | `quiz_attempts.submitted_at` |
| duration_seconds | int or null | server-measured duration | `quiz_attempts.duration_seconds` |
| score, max_score | float or null | points earned / possible | `quiz_attempts.score`, `max_score` |
| percentage | float or null | 0–100 | `quiz_attempts.percentage` |
| correct_count, incorrect_count, unanswered_count | int or null | per-question outcome counts | `quiz_attempts.*_count` |

### `quiz_answers`
One row per saved answer, **last saved** in the window. Re-saving an answer moves its time: only the final answer is stored.

| Column | Type | Meaning | Source |
|---|---|---|---|
| attempt_id | uuid | attempt | `quiz_answers.attempt_id` |
| analytics_id | uuid | student | via `quiz_attempts.user_id` |
| question_id | uuid | question (per quiz version) | `quiz_answers.question_id` |
| question_type | `single_choice`/`multiple_choice`/`true_false`/`short_answer` | | `questions.question_type` |
| selected_option_ids | string or null | chosen option ids separated by `;`; **always null for short answers** (the text is never exported) | `quiz_answers.answer_value.optionIds` |
| is_correct | bool or null | null until the attempt is graded | `quiz_answers.is_correct` |
| points_earned | float or null | | `quiz_answers.points_earned` |
| answered_at | time | last save of this answer | `quiz_answers.answered_at` |
| seconds_since_attempt_start | int | `answered_at − started_at`. For time on each question and every change of answer use `answer_events` | computed |
| attempt_number | int | the how-many-th attempt of this student at this quiz (any version, any status), by start time; 1 = first | computed from `quiz_attempts` |
| display_order | int or null | 1-based place of the question on this student's screen. Equals the authoring order unless the version shuffles questions; the per-attempt shuffle is rebuilt exactly as the quiz player received it | computed (`AttemptService::studentQuestions`) |

### `answer_events`
One row per answer **save that changed the answer**, saved in the window: the first answer (`set`), a different answer (`change`) or emptying it
(`clear`). Re-saving the same answer adds no row. Recorded from database migration **010** on: there are no rows for earlier activity, and until 010
runs on the host the export answers `409 MIGRATION_PENDING`. Join to `quiz_answers` and `items` on `attempt_id` / `question_id`.

| Column | Type | Meaning | Source |
|---|---|---|---|
| attempt_id | uuid | attempt | `answer_saves.attempt_id` |
| analytics_id | uuid | student | via `quiz_attempts.user_id` |
| question_id | uuid | question | `answer_saves.question_id` |
| seq | int | 1, 2, 3 … order of the saves within the attempt (all questions) | `answer_saves.seq` |
| action | `set`/`change`/`clear` | what the save did | `answer_saves.action` |
| source | `autosave`/`submit` | a save from the quiz player, or an answer sent with the submission | `answer_saves.source` |
| selected_option_ids | string or null | the chosen option ids after this save, separated by `;`; **null for short answers and for `clear`** (text is never stored) | `answer_saves.option_ids` |
| visible_ms | int or null | milliseconds the question was on screen (tab visible) since its previous save, **as the quiz player measured it**; the server caps it at the time since that previous save (or since the attempt started). Null for submit-batch answers and older clients | `answer_saves.visible_ms` |
| ms_since_previous_save | int | milliseconds since the attempt's previous row (any question), or since the attempt started for `seq` 1; server clock | computed |
| seconds_since_attempt_start | int | `saved_at − started_at` | computed |
| saved_at | time | when the server stored it | `answer_saves.saved_at` |

Notes: time on a question ≈ the sum of its `visible_ms`. Time spent on a question that was never answered, and time after the last save, is not
recorded. `visible_ms` comes from the browser, so treat it as a measurement, not proof; it is never used for scoring.

### `items`
The item dictionary: one row per question of every quiz version that an eligible student **started** in the window (the same window as
`quiz_attempts`, so the two exports join). **No text:** no prompt, explanation, option text or accepted short answer.

| Column | Type | Meaning | Source |
|---|---|---|---|
| question_id | uuid | question (joins `quiz_answers`, `answer_events`) | `questions.id` |
| quiz_id | uuid | quiz | `quiz_versions.quiz_id` |
| quiz_version_id | uuid | version the question belongs to | `questions.quiz_version_id` |
| version_number | int | 1, 2 … within the quiz | `quiz_versions.version_number` |
| quiz_type | `official`/`community` | | `quizzes.quiz_type` |
| subject_id | uuid or null | subject of the quiz (as it is now) | `quizzes.subject_id` |
| quiz_topic_id | uuid or null | topic of the quiz (as it is now) | `quizzes.topic_id` |
| quiz_difficulty | `easy`/`medium`/`hard` or null | difficulty **of this version** | `quiz_versions.settings.meta.difficulty` |
| question_topic_id | uuid or null | topic of the question, if set (the skill tag for knowledge tracing) | `questions.topic_id` |
| question_difficulty | `easy`/`medium`/`hard` or null | difficulty of the question, if set | `questions.difficulty` |
| question_type | `single_choice`/`multiple_choice`/`true_false`/`short_answer` | | `questions.question_type` |
| points | int | points the question is worth | `questions.points` |
| position | int | authoring order within the version (the screen order per attempt is `quiz_answers.display_order`) | `questions.position` |
| option_count | int or null | number of options; **null for short answers** | `question_options` |
| correct_option_ids | string or null | the correct option ids separated by `;` (the answer key as ids only); **null for short answers** | `question_options.is_correct` |

### `events`
One row per analytics event in the window. Meanings: [events.md](events.md).

| Column | Type | Meaning | Source |
|---|---|---|---|
| event_id | uuid | event key (UUIDv7) | `analytics_events.id` |
| analytics_id | uuid | student | `users.analytics_id` |
| event_name | string | one of the 30 names in events.md | `analytics_events.event_name` |
| occurred_at | time | | `analytics_events.occurred_at` |
| entity_type | string or null | e.g. `quiz`, `task` | `analytics_events.entity_type` |
| entity_id | string or null | content id; **blank for private entities** (task, note, goal, focus_session, feedback, xp) | `analytics_events.entity_id` |
| source | `server` | where it was recorded | `analytics_events.source` |
| application_version | string or null | app version at the time | `analytics_events.application_version` |
| metadata | JSON string | **whitelisted** keys only, scalars only (see below), `{}` if none | `analytics_events.metadata` |

Whitelisted metadata (`DatasetExporter::EVENT_META`):

| Event | Keys |
|---|---|
| login_completed | deviceNew |
| resource_viewed | type |
| quiz_started, question_answered, quiz_abandoned, quiz_reviewed, community_quiz_attempted | attemptId |
| quiz_submitted | attemptId, percentage, timedOut, durationSeconds |
| community_quiz_published | version |
| feedback_submitted | category |
| streak_updated | current, longest |
| xp_awarded | amount, reason, source |
| focus_started | timerType, plannedSeconds |
| focus_completed | timerType, plannedSeconds, focusSeconds |
| note_created | linked |
| task_created, task_completed | sourceType |

Every other key is dropped. `content_reported.reason` is free text and is **never** exported.

### `xp`
The XP ledger: one row per award in the window. There is no running total; sum `amount` per student yourself.

| Column | Type | Meaning | Source |
|---|---|---|---|
| xp_event_id | uuid | ledger entry | `xp_events.id` |
| analytics_id | uuid | student who received the XP | `users.analytics_id` |
| amount | int | XP granted (after daily caps) | `xp_events.amount` |
| source_type | string | `quiz`, `assignment`, `task`, `focus`, `challenge`, `creator` | `xp_events.source_type` |
| source_id | string or null | the quiz/assignment/challenge id (`creator`: the quiz); **blank for `task` and `focus`** | `xp_events.source_id` |
| reason | string | fixed code, e.g. `quiz_completed`, `quiz_improved`, `task_completed`, `creator_rating` | `xp_events.reason` |
| created_at | time | | `xp_events.created_at` |

### `workspace_daily`
One row per student per UTC day with any workspace activity in the window. Counts and minutes only, no text.

| Column | Type | Meaning | Source |
|---|---|---|---|
| analytics_id | uuid | student | `users.analytics_id` |
| date | `YYYY-MM-DD` | UTC day | |
| tasks_created | int | tasks created that day | `tasks.created_at` |
| tasks_completed | int | tasks whose (current) completion time is that day | `tasks.completed_at` |
| notes_created | int | notes created that day | `notes.created_at` |
| goals_created | int | goals created that day | `goals.created_at` |
| focus_sessions_completed | int | completed focus timers (breaks excluded) | `focus_sessions` (status `completed`, ended that day) |
| focus_minutes | int | `floor(sum(focus_seconds) / 60)` of those sessions; pauses excluded | `focus_sessions.focus_seconds` |

Caveats: counts come from the rows that **exist now**. A task or note the student deleted is no longer counted, and a task that was re-opened has no
`completed_at`. Interrupted or cancelled focus sessions are not counted, the same rule as the admin overview. If `from`/`to` fall inside a day, only the
activity inside the window is counted for that day.

### `student_weekly`
Weekly activity on a **relative** time axis, for studying progress without calendar dates. One row per student and week with activity inside the window.

| Column | Type | Meaning |
|---|---|---|
| student_key | id | Pseudonym that is **new in every export**. It does not join with `analytics_id`, with other datasets, or with another export. |
| week_index | int | Whole weeks since the student signed up (0 = the first seven days). |
| active_days | int | Distinct UTC days with any of the activity below. |
| quizzes_submitted | int | Quiz attempts submitted. |
| mean_percentage | float | Mean score of those attempts; empty when there were none. |
| xp_earned | int | XP gained. |
| tasks_completed | int | Personal tasks completed (count only). |
| focus_minutes | int | Minutes of completed focus sessions, breaks excluded. |

- **Small groups are suppressed:** a `week_index` appears only when at least `minStudents` students have a row for it. The default is 5; with a small class an export can then be empty.
- `minStudents` (query parameter of this dataset only, 1 to 1000, admin only) lowers or raises the threshold. **A lower value raises the risk of re-identifying a student**; with 1 nothing is suppressed.
  Use a value below 5 only with written consent from the students (and guardians where required). The value used is written to the audit log.
- This is not full k-anonymity: a row with unusual numbers can still stand out to someone who knows the class. Treat the file as personal data.
- Weeks cut by `from` or `to` are partial. Only activity inside the window is counted.

## Kept on the device only (never exported, not a dataset)

Offline queue (0.7.0): a task or note created or edited without a connection is kept in the browser's `localStorage` under `aryahub.queue.<user id>` until it is sent. It is removed when sent or on sign-out. Nothing new is recorded on the server: sending it uses the same API calls and events as an online save. The UI says so next to the save ("جزئیات").

## Question types added in 0.7.0

`question_type` may also be `fill_blank`, `matching` or `ordering`. For `fill_blank`, `selected_option_ids`, `option_count` and `correct_option_ids` are empty (as for `short_answer`). For `matching` and `ordering` answers, `selected_option_ids` is empty and `correct_option_ids` is empty: the answer is a pairing or a sequence, and only `is_correct`, timing and the set/change/clear history are exported.

The chatbot import page records nothing about the pasted text. Saving a quiz records the same events and audit entries as other quiz creation.

## Review (0.7.0, migration 014)

New event `review_answered` (in the `events` export): entity is the question, `metadata` holds `known` (true = "می‌دانم", false = "برای مرور", self-reported, never scored) and `quizId`. It is written only when the student's review is enabled.

Stored but not exported as a dataset: `review_items` (user, question, source quiz/flashcard, box 0-4, lapses, due time, last review) and `review_prefs` (on/off, daily limit). Deleted with the account. The review page says what is stored ("جزئیات").

## Planner (0.7.0, migration 015)

No new events. Stored for the student only and not exported as a dataset: `task_plans` (planned day, estimate, time block, subject, checklist, bookmark, repeat rule), `planner_prefs` (daily minutes), `planner_templates` (name and tasks). Time spent comes from the existing focus sessions. Deleted with the account. The planner page says this ("جزئیات"). A repeating task creates its next occurrence on completion without a `task_created` event.

## Study groups, weekly challenge, search (0.7.0, migration 016)

No new events. Stored and not exported as a dataset: `study_groups`, `study_group_members` (active or removed, join time), `study_group_quizzes`, `weekly_challenges` (admin). Challenge and group rankings are computed from existing attempts and XP. Search text is not stored. Groups and the challenge card say what others can see ("جزئیات"). Memberships and owned groups are deleted with the account.

## My data and display settings (0.7.0)

No new events or tables. `GET /api/me/export` returns the caller's own rows (no password, token or device hashes) and is not recorded. Theme, text size and motion are kept in the browser's local storage only. Self-deletion uses the same routine as admin deletion and leaves the same `user.deleted` audit row (internal id and counts), with no actor and `self: true`.

## Admin views (0.7.0)

No new data. `GET /api/admin/analytics/learning` aggregates submitted student attempts (question and quiz text, counts, percentages, seconds; no user id). `GET /api/admin/status` reads session times, the newest backup file time, applied migrations and the app log, with e-mails, quoted values, tokens and paths removed.

## Attachments (0.8.0, migration 017)

Table `content_files`: item (resource or assignment), original file name, random disk name, extension, type, size, uploading administrator, time. The bytes are in `storage/uploads/content`. Only the administrator uploads. Downloads are **not** recorded. Not part of any research export. Shown to the administrator in the upload panel.

## Bulk entry (0.8.0)

`POST /api/admin/import` reads pasted CSV, Excel cells or JSON (`aryahub.content.v1`). The pasted text is **not** stored or logged. It creates ordinary subjects, topics, assignments, exams and resources; each gets one audit row (`via: import`). The chatbot prompt is built in the browser; the site calls no AI service.

## Subjects and topics by name (0.8.1)

No new table or column. Admin create/update calls accept `subjectName` / `topicName` (found or created; matching ignores spaces, ZWNJ, Arabic yeh/kaf, case); a topic without a subject goes under «عمومی»; an archived name typed again is re-activated. Creations, re-activations and merges are written to the audit log.

## Study room (0.9.0, migration 018)

`study_prefs`: the student's clock and rhythm settings. `study_sessions`: per focus session the rhythm, break length, optional one-line intention, mood, a 1-5 reflection and an optional subject. Study time itself is the existing `focus_sessions` row and its existing events. Intention, mood and reflection are **not** part of any research export and are not shown to the administrator. They are listed on "My data", included in the JSON copy and deleted with the account. Breaks are not recorded.

Study room, migration 019 (not part of any research export): `study_mixes` holds the sound mixes a student saved (name, level per sound); `study_plants` holds which plant a room session was given. Whether it grew or withered is computed from `focus_sessions`. Both appear in the student's own data copy and are deleted with the account.

Study room, stage C (not part of any research export):
- Missions, the shielded study streak, weekly and yearly statistics, the best hour and the unlocked looks are **computed from `focus_sessions`** (and `study_sessions.intention` for one mission) when the student asks; nothing extra is stored. A finished mission adds one `xp_events` row (`source_type = study_mission`, `source_id` = `minutes`, `rounds` or `intention`; 10 XP each, once per Tehran day) and the existing `xp_awarded` event. The server only knows that the timer ran, not that anyone studied.
- The setting `together` (default off) is part of `study_prefs.settings`.
- "Studying together", table `study_presence` (migration 020), written only while the setting is on **and** a focus session is running, at most six requests a minute: `token` = HMAC-SHA256 with the server secret of the UTC date and the account id; `seen_at` = last heartbeat. No account id, name, IP address, subject or text. A row counts for 150 seconds and is deleted after 10 minutes (on any heartbeat or when anyone opens the study room, so no cron is needed; cron also does it), or at once when the student turns the feature off. Only the total is shown, and only from 3. The token is pseudonymous, not anonymous, to someone holding both the database and the secret while the row exists. The ordinary rate limiter keeps its usual hashed counter for the request. Not in exports or the personal data copy (it cannot be listed per account); explained on "My data".
- The "your week" picture is drawn in the browser and never sent to the server.

## Permanent deletion of content (administrator)
Deleting a quiz, assignment, exam or resource for good is a hard delete: its attempts, answers, answer history, review cards, ratings, reports, files, links, suggestions and the `analytics_events` rows whose entity is that item or its questions are removed. **Exports and statistics made afterwards no longer contain them**, so they can differ from earlier ones. Kept: XP rows (their `source_id` may point at something that no longer exists), badges, streaks, focus sessions and tasks (link removed), and the audit row with the title and the removed counts. Take an export first if the data matters for research.
