-- Quiz system with versioned content. Immutability of published versions: see 007_integrity_triggers.optional.sql AND the application guard.
CREATE TABLE quizzes (
  id UUID NOT NULL,
  title VARCHAR(200) NOT NULL, description TEXT NULL,
  subject_id UUID NULL, topic_id UUID NULL,
  created_by UUID NOT NULL,
  quiz_type ENUM('official','community') NOT NULL,
  visibility ENUM('private','shared','public') NOT NULL DEFAULT 'private',
  status ENUM('draft','pending_review','published','rejected','archived') NOT NULL DEFAULT 'draft',
  difficulty ENUM('easy','medium','hard') NULL,
  estimated_duration_minutes INT NULL,
  current_version_id UUID NULL,   -- version students start; FK added below (circular with quiz_versions)
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, published_at DATETIME(3) NULL, archived_at DATETIME(3) NULL,
  PRIMARY KEY (id), KEY idx_quizzes_creator (created_by), KEY idx_quizzes_status_vis (status, visibility),
  CONSTRAINT chk_quiz_duration CHECK (estimated_duration_minutes IS NULL OR estimated_duration_minutes > 0),
  CONSTRAINT fk_quiz_subject FOREIGN KEY (subject_id) REFERENCES subjects(id),
  CONSTRAINT fk_quiz_topic   FOREIGN KEY (topic_id)   REFERENCES topics(id),
  CONSTRAINT fk_quiz_creator FOREIGN KEY (created_by) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE quiz_versions (
  id UUID NOT NULL, quiz_id UUID NOT NULL,
  version_number INT NOT NULL, schema_version INT NOT NULL DEFAULT 1,
  title VARCHAR(200) NOT NULL, description TEXT NULL,
  settings JSON NOT NULL DEFAULT '{}',
  created_by UUID NOT NULL, created_at DATETIME(3) NOT NULL,
  published_at DATETIME(3) NULL,   -- set => frozen
  PRIMARY KEY (id), UNIQUE KEY uq_quiz_version (quiz_id, version_number),
  CONSTRAINT chk_version_number CHECK (version_number >= 1),
  CONSTRAINT fk_qv_quiz    FOREIGN KEY (quiz_id) REFERENCES quizzes(id),
  CONSTRAINT fk_qv_creator FOREIGN KEY (created_by) REFERENCES users(id)
) {{T}};
-- @@
ALTER TABLE quizzes ADD CONSTRAINT fk_quiz_current_version FOREIGN KEY (current_version_id) REFERENCES quiz_versions(id);
-- @@
CREATE TABLE questions (
  id UUID NOT NULL, quiz_version_id UUID NOT NULL,
  question_type ENUM('single_choice','multiple_choice','true_false','short_answer') NOT NULL,
  prompt TEXT NOT NULL, explanation TEXT NULL,
  position INT NOT NULL, points INT NOT NULL DEFAULT 1,
  difficulty ENUM('easy','medium','hard') NULL, topic_id UUID NULL,
  metadata JSON NOT NULL DEFAULT '{}',
  PRIMARY KEY (id), UNIQUE KEY uq_question_pos (quiz_version_id, position),
  CONSTRAINT chk_q_prompt CHECK (CHAR_LENGTH(TRIM(prompt)) > 0),
  CONSTRAINT chk_q_pos CHECK (position >= 0),
  CONSTRAINT chk_q_points CHECK (points > 0),
  CONSTRAINT fk_q_version FOREIGN KEY (quiz_version_id) REFERENCES quiz_versions(id),
  CONSTRAINT fk_q_topic   FOREIGN KEY (topic_id) REFERENCES topics(id)
) {{T}};
-- @@
-- is_correct is NEVER sent to a client before submission. For short_answer, rows are the accepted answers (is_correct = 1).
CREATE TABLE question_options (
  id UUID NOT NULL, question_id UUID NOT NULL,
  option_text VARCHAR(1000) NOT NULL, position INT NOT NULL,
  is_correct TINYINT(1) NOT NULL DEFAULT 0,
  metadata JSON NOT NULL DEFAULT '{}',
  PRIMARY KEY (id), UNIQUE KEY uq_option_pos (question_id, position),
  CONSTRAINT chk_o_text CHECK (CHAR_LENGTH(TRIM(option_text)) > 0),
  CONSTRAINT chk_o_pos CHECK (position >= 0),
  CONSTRAINT chk_o_correct CHECK (is_correct IN (0,1)),
  CONSTRAINT fk_o_question FOREIGN KEY (question_id) REFERENCES questions(id)
) {{T}};
-- @@
CREATE TABLE quiz_attempts (
  id UUID NOT NULL, quiz_version_id UUID NOT NULL, user_id UUID NOT NULL,
  status ENUM('in_progress','submitted','abandoned','expired') NOT NULL DEFAULT 'in_progress',
  started_at DATETIME(3) NOT NULL, submitted_at DATETIME(3) NULL,
  score DECIMAL(8,2) NULL, max_score DECIMAL(8,2) NULL, percentage DECIMAL(5,2) NULL,
  duration_seconds INT NULL,
  correct_count INT NULL, incorrect_count INT NULL, unanswered_count INT NULL,
  -- MariaDB has no partial indexes: open_flag is 1 only while in progress, NULL otherwise; NULLs never collide in a UNIQUE key.
  open_flag TINYINT GENERATED ALWAYS AS (CASE WHEN status = 'in_progress' THEN 1 ELSE NULL END) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attempt_in_progress (user_id, quiz_version_id, open_flag),
  KEY idx_attempts_user (user_id, started_at), KEY idx_attempts_version (quiz_version_id, status),
  CONSTRAINT chk_attempt_score CHECK (score IS NULL OR score >= 0),
  CONSTRAINT chk_attempt_pct CHECK (percentage IS NULL OR (percentage >= 0 AND percentage <= 100)),
  CONSTRAINT chk_attempt_duration CHECK (duration_seconds IS NULL OR duration_seconds >= 0),
  CONSTRAINT chk_attempt_submitted CHECK ((status = 'submitted') = (submitted_at IS NOT NULL AND score IS NOT NULL)),
  CONSTRAINT fk_att_version FOREIGN KEY (quiz_version_id) REFERENCES quiz_versions(id),
  CONSTRAINT fk_att_user    FOREIGN KEY (user_id) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE quiz_answers (
  id UUID NOT NULL, attempt_id UUID NOT NULL, question_id UUID NOT NULL,
  selected_option_id UUID NULL,
  answer_value JSON NULL,
  is_correct TINYINT(1) NULL, points_earned DECIMAL(8,2) NULL,
  answered_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_answer (attempt_id, question_id),
  CONSTRAINT chk_ans_correct CHECK (is_correct IS NULL OR is_correct IN (0,1)),
  CONSTRAINT chk_ans_points CHECK (points_earned IS NULL OR points_earned >= 0),
  CONSTRAINT fk_ans_attempt  FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id),
  CONSTRAINT fk_ans_question FOREIGN KEY (question_id) REFERENCES questions(id),
  CONSTRAINT fk_ans_option   FOREIGN KEY (selected_option_id) REFERENCES question_options(id)
) {{T}};
-- @@
CREATE TABLE quiz_ratings (
  id UUID NOT NULL, quiz_id UUID NOT NULL, user_id UUID NOT NULL,
  rating INT NOT NULL, feedback TEXT NULL,
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_rating (quiz_id, user_id),
  CONSTRAINT chk_rating CHECK (rating BETWEEN 1 AND 5),
  CONSTRAINT fk_rate_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id),
  CONSTRAINT fk_rate_user FOREIGN KEY (user_id) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE quiz_reports (
  id UUID NOT NULL, quiz_id UUID NOT NULL, reporter_user_id UUID NOT NULL,
  reason VARCHAR(200) NOT NULL, description TEXT NULL,
  status ENUM('open','reviewing','resolved','dismissed') NOT NULL DEFAULT 'open',
  created_at DATETIME(3) NOT NULL, reviewed_at DATETIME(3) NULL, reviewed_by UUID NULL,
  PRIMARY KEY (id), KEY idx_reports_status (status),
  CONSTRAINT fk_rep_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id),
  CONSTRAINT fk_rep_user FOREIGN KEY (reporter_user_id) REFERENCES users(id),
  CONSTRAINT fk_rep_rev  FOREIGN KEY (reviewed_by) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE assignment_quizzes (
  assignment_id UUID NOT NULL, quiz_id UUID NOT NULL, PRIMARY KEY (assignment_id, quiz_id),
  CONSTRAINT fk_aq_asg FOREIGN KEY (assignment_id) REFERENCES assignments(id),
  CONSTRAINT fk_aq_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id)
) {{T}};
-- @@
CREATE TABLE exam_quizzes (
  exam_id UUID NOT NULL, quiz_id UUID NOT NULL, PRIMARY KEY (exam_id, quiz_id),
  CONSTRAINT fk_eq_exam FOREIGN KEY (exam_id) REFERENCES exams(id),
  CONSTRAINT fk_eq_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id)
) {{T}};
-- @@
CREATE TABLE resource_quizzes (
  resource_id UUID NOT NULL, quiz_id UUID NOT NULL, PRIMARY KEY (resource_id, quiz_id),
  CONSTRAINT fk_rq_res FOREIGN KEY (resource_id) REFERENCES resources(id),
  CONSTRAINT fk_rq_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id)
) {{T}};
