-- Personal workspace. Focus time is only what the student explicitly started; tab-open time is never recorded here.
CREATE TABLE tasks (
  id UUID NOT NULL, user_id UUID NOT NULL,
  title VARCHAR(200) NOT NULL, description TEXT NULL,
  status ENUM('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending',
  priority ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
  due_at DATETIME(3) NULL, completed_at DATETIME(3) NULL,
  source_type ENUM('manual','assignment','exam','quiz','resource','goal') NOT NULL DEFAULT 'manual',
  source_id VARCHAR(64) NULL,
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), KEY idx_tasks_user_status (user_id, status), KEY idx_tasks_due (user_id, due_at),
  CONSTRAINT chk_task_title CHECK (CHAR_LENGTH(TRIM(title)) > 0),
  CONSTRAINT chk_task_completed CHECK ((status = 'completed') = (completed_at IS NOT NULL)),
  CONSTRAINT chk_task_source CHECK (source_type = 'manual' OR source_id IS NOT NULL),
  CONSTRAINT fk_task_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE notes (
  id UUID NOT NULL, user_id UUID NOT NULL,
  title VARCHAR(200) NOT NULL, content MEDIUMTEXT NOT NULL,
  subject_id UUID NULL,
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, archived_at DATETIME(3) NULL,
  PRIMARY KEY (id), KEY idx_notes_user (user_id),
  CONSTRAINT fk_note_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_note_subject FOREIGN KEY (subject_id) REFERENCES subjects(id)
) {{T}};
-- @@
CREATE TABLE note_links (
  note_id UUID NOT NULL,
  entity_type ENUM('resource','assignment','exam','quiz','task') NOT NULL,
  entity_id VARCHAR(64) NOT NULL,
  PRIMARY KEY (note_id, entity_type, entity_id),
  CONSTRAINT fk_nl_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE goals (
  id UUID NOT NULL, user_id UUID NOT NULL,
  title VARCHAR(200) NOT NULL, description TEXT NULL,
  target_value DECIMAL(12,2) NOT NULL, current_value DECIMAL(12,2) NOT NULL DEFAULT 0, unit VARCHAR(40) NULL,
  start_at DATETIME(3) NULL, end_at DATETIME(3) NULL,
  status ENUM('active','completed','cancelled','expired') NOT NULL DEFAULT 'active',
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), KEY idx_goals_user (user_id, status),
  CONSTRAINT chk_goal_target CHECK (target_value > 0),
  CONSTRAINT chk_goal_current CHECK (current_value >= 0),
  CONSTRAINT fk_goal_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE focus_sessions (
  id UUID NOT NULL, user_id UUID NOT NULL,
  timer_type ENUM('focus_25','focus_50','short_break','long_break','custom') NOT NULL,
  status ENUM('active','paused','completed','cancelled','interrupted') NOT NULL DEFAULT 'active',
  planned_seconds INT NOT NULL, focus_seconds INT NOT NULL DEFAULT 0,   -- actual running time, excluding pauses
  started_at DATETIME(3) NOT NULL, last_resumed_at DATETIME(3) NULL, ended_at DATETIME(3) NULL,
  task_id UUID NULL, quiz_id UUID NULL, assignment_id UUID NULL, resource_id UUID NULL, goal_id UUID NULL,
  created_at DATETIME(3) NOT NULL,
  live_flag TINYINT GENERATED ALWAYS AS (CASE WHEN status IN ('active','paused') THEN 1 ELSE NULL END) STORED,
  PRIMARY KEY (id), KEY idx_focus_user (user_id, started_at),
  UNIQUE KEY uq_focus_one_live (user_id, live_flag),
  CONSTRAINT chk_focus_planned CHECK (planned_seconds > 0),
  CONSTRAINT chk_focus_actual CHECK (focus_seconds >= 0),
  CONSTRAINT chk_focus_ended CHECK ((status IN ('completed','cancelled','interrupted')) = (ended_at IS NOT NULL)),
  CONSTRAINT fk_focus_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_focus_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE SET NULL,
  CONSTRAINT fk_focus_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id),
  CONSTRAINT fk_focus_asg  FOREIGN KEY (assignment_id) REFERENCES assignments(id),
  CONSTRAINT fk_focus_res  FOREIGN KEY (resource_id) REFERENCES resources(id),
  CONSTRAINT fk_focus_goal FOREIGN KEY (goal_id) REFERENCES goals(id) ON DELETE SET NULL
) {{T}};
