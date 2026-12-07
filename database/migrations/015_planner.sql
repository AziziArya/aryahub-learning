-- Planner: planning details of a task, the student's daily time budget and saved week templates. Additive only.
CREATE TABLE task_plans (
  task_id UUID NOT NULL,
  user_id UUID NOT NULL,
  subject_id UUID NULL,
  planned_date DATE NULL,
  estimate_minutes INT NULL,
  block_start INT NULL,
  block_end INT NULL,
  checklist TEXT NULL,
  important TINYINT(1) NOT NULL DEFAULT 0,
  repeat_rule VARCHAR(40) NULL,
  repeated TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (task_id),
  KEY idx_plan_day (user_id, planned_date),
  CONSTRAINT chk_plan_estimate CHECK (estimate_minutes IS NULL OR estimate_minutes BETWEEN 1 AND 1440),
  CONSTRAINT chk_plan_block CHECK ((block_start IS NULL AND block_end IS NULL) OR (block_start >= 0 AND block_end <= 1440 AND block_end > block_start)),
  CONSTRAINT fk_plan_task FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
  CONSTRAINT fk_plan_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_plan_subject FOREIGN KEY (subject_id) REFERENCES subjects(id)
) {{T}};
-- @@
CREATE TABLE planner_prefs (
  user_id UUID NOT NULL,
  daily_minutes INT NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT chk_planner_minutes CHECK (daily_minutes BETWEEN 15 AND 960),
  CONSTRAINT fk_planner_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE planner_templates (
  id UUID NOT NULL,
  user_id UUID NOT NULL,
  name VARCHAR(100) NOT NULL,
  items TEXT NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_templates_user (user_id),
  CONSTRAINT fk_template_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
