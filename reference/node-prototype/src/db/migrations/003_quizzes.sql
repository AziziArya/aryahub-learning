-- Quiz system with immutable published versions. (spec s.119-130, s.155; BUILD s.48)
CREATE TABLE quizzes (
  id TEXT PRIMARY KEY,
  title TEXT NOT NULL, description TEXT,
  subject_id TEXT REFERENCES subjects(id), topic_id TEXT REFERENCES topics(id),
  created_by TEXT NOT NULL REFERENCES users(id),
  quiz_type TEXT NOT NULL CHECK (quiz_type IN ('official','community')),
  visibility TEXT NOT NULL DEFAULT 'private' CHECK (visibility IN ('private','shared','public')),
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','pending_review','published','rejected','archived')),
  difficulty TEXT CHECK (difficulty IN ('easy','medium','hard')),
  estimated_duration_minutes INTEGER CHECK (estimated_duration_minutes IS NULL OR estimated_duration_minutes > 0),
  current_version_id TEXT,          -- the version students start; set on publish
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, published_at TEXT, archived_at TEXT
);
CREATE INDEX idx_quizzes_creator ON quizzes(created_by);
CREATE INDEX idx_quizzes_status_vis ON quizzes(status, visibility);

-- A version with published_at set is frozen by the triggers below. Attempts always reference a version.
CREATE TABLE quiz_versions (
  id TEXT PRIMARY KEY,
  quiz_id TEXT NOT NULL REFERENCES quizzes(id),
  version_number INTEGER NOT NULL CHECK (version_number >= 1),
  schema_version INTEGER NOT NULL DEFAULT 1,
  title TEXT NOT NULL, description TEXT,
  settings TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(settings)),  -- e.g. show_answers_during_attempt, time_limit
  created_by TEXT NOT NULL REFERENCES users(id),
  created_at TEXT NOT NULL,
  published_at TEXT,
  UNIQUE (quiz_id, version_number)
);

CREATE TABLE questions (
  id TEXT PRIMARY KEY,
  quiz_version_id TEXT NOT NULL REFERENCES quiz_versions(id),
  question_type TEXT NOT NULL CHECK (question_type IN ('single_choice','multiple_choice','true_false','short_answer')),
  prompt TEXT NOT NULL CHECK (length(trim(prompt)) > 0),
  explanation TEXT,
  position INTEGER NOT NULL CHECK (position >= 0),
  points INTEGER NOT NULL DEFAULT 1 CHECK (points > 0),
  difficulty TEXT CHECK (difficulty IN ('easy','medium','hard')),
  topic_id TEXT REFERENCES topics(id),
  metadata TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(metadata)),
  UNIQUE (quiz_version_id, position)
);

-- For short_answer, rows are the accepted answers (is_correct = 1). is_correct is NEVER sent to the client before submission.
CREATE TABLE question_options (
  id TEXT PRIMARY KEY,
  question_id TEXT NOT NULL REFERENCES questions(id),
  option_text TEXT NOT NULL CHECK (length(trim(option_text)) > 0),
  position INTEGER NOT NULL CHECK (position >= 0),
  is_correct INTEGER NOT NULL DEFAULT 0 CHECK (is_correct IN (0,1)),
  metadata TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(metadata)),
  UNIQUE (question_id, position)
);

CREATE TRIGGER trg_versions_frozen_update BEFORE UPDATE ON quiz_versions
WHEN OLD.published_at IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;
CREATE TRIGGER trg_versions_frozen_delete BEFORE DELETE ON quiz_versions
WHEN OLD.published_at IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;

CREATE TRIGGER trg_questions_frozen_insert BEFORE INSERT ON questions
WHEN (SELECT published_at FROM quiz_versions WHERE id = NEW.quiz_version_id) IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;
CREATE TRIGGER trg_questions_frozen_update BEFORE UPDATE ON questions
WHEN (SELECT published_at FROM quiz_versions WHERE id = OLD.quiz_version_id) IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;
CREATE TRIGGER trg_questions_frozen_delete BEFORE DELETE ON questions
WHEN (SELECT published_at FROM quiz_versions WHERE id = OLD.quiz_version_id) IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;

CREATE TRIGGER trg_options_frozen_insert BEFORE INSERT ON question_options
WHEN (SELECT v.published_at FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE q.id = NEW.question_id) IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;
CREATE TRIGGER trg_options_frozen_update BEFORE UPDATE ON question_options
WHEN (SELECT v.published_at FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE q.id = OLD.question_id) IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;
CREATE TRIGGER trg_options_frozen_delete BEFORE DELETE ON question_options
WHEN (SELECT v.published_at FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE q.id = OLD.question_id) IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'published quiz version is immutable'); END;

-- The attempt is the authoritative historical result (s.128). Users/versions are RESTRICTed, never cascaded.
CREATE TABLE quiz_attempts (
  id TEXT PRIMARY KEY,
  quiz_version_id TEXT NOT NULL REFERENCES quiz_versions(id),
  user_id TEXT NOT NULL REFERENCES users(id),
  status TEXT NOT NULL DEFAULT 'in_progress' CHECK (status IN ('in_progress','submitted','abandoned','expired')),
  started_at TEXT NOT NULL,
  submitted_at TEXT,
  score REAL CHECK (score IS NULL OR score >= 0),
  max_score REAL CHECK (max_score IS NULL OR max_score >= 0),
  percentage REAL CHECK (percentage IS NULL OR (percentage >= 0 AND percentage <= 100)),
  duration_seconds INTEGER CHECK (duration_seconds IS NULL OR duration_seconds >= 0),
  correct_count INTEGER, incorrect_count INTEGER, unanswered_count INTEGER,
  CHECK ((status = 'submitted') = (submitted_at IS NOT NULL AND score IS NOT NULL))
);
-- At most one open attempt per user per version: enables resume and blocks double-start races.
CREATE UNIQUE INDEX uq_attempt_in_progress ON quiz_attempts(user_id, quiz_version_id) WHERE status = 'in_progress';
CREATE INDEX idx_attempts_user ON quiz_attempts(user_id, started_at);
CREATE INDEX idx_attempts_version ON quiz_attempts(quiz_version_id, status);

CREATE TABLE quiz_answers (
  id TEXT PRIMARY KEY,
  attempt_id TEXT NOT NULL REFERENCES quiz_attempts(id),
  question_id TEXT NOT NULL REFERENCES questions(id),
  selected_option_id TEXT REFERENCES question_options(id),
  answer_value TEXT CHECK (answer_value IS NULL OR json_valid(answer_value)),  -- multi-select ids / short text
  is_correct INTEGER CHECK (is_correct IS NULL OR is_correct IN (0,1)),       -- NULL until scored server-side
  points_earned REAL CHECK (points_earned IS NULL OR points_earned >= 0),
  answered_at TEXT NOT NULL,
  UNIQUE (attempt_id, question_id)
);

CREATE TABLE quiz_ratings (
  id TEXT PRIMARY KEY, quiz_id TEXT NOT NULL REFERENCES quizzes(id), user_id TEXT NOT NULL REFERENCES users(id),
  rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5), feedback TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  UNIQUE (quiz_id, user_id)
);
CREATE TABLE quiz_reports (
  id TEXT PRIMARY KEY, quiz_id TEXT NOT NULL REFERENCES quizzes(id), reporter_user_id TEXT NOT NULL REFERENCES users(id),
  reason TEXT NOT NULL, description TEXT,
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','reviewing','resolved','dismissed')),
  created_at TEXT NOT NULL, reviewed_at TEXT, reviewed_by TEXT REFERENCES users(id)
);
CREATE INDEX idx_reports_status ON quiz_reports(status);

CREATE TABLE assignment_quizzes (assignment_id TEXT NOT NULL REFERENCES assignments(id), quiz_id TEXT NOT NULL REFERENCES quizzes(id), PRIMARY KEY (assignment_id, quiz_id));
CREATE TABLE exam_quizzes       (exam_id TEXT NOT NULL REFERENCES exams(id),             quiz_id TEXT NOT NULL REFERENCES quizzes(id), PRIMARY KEY (exam_id, quiz_id));
CREATE TABLE resource_quizzes   (resource_id TEXT NOT NULL REFERENCES resources(id),     quiz_id TEXT NOT NULL REFERENCES quizzes(id), PRIMARY KEY (resource_id, quiz_id));
