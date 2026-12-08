-- Study room: each student's settings, and what the ritual around a focus session holds. Time itself stays in focus_sessions. Additive only.
CREATE TABLE study_prefs (
  user_id UUID NOT NULL,
  settings TEXT NOT NULL,                 -- JSON, only values the application knows
  updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_study_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE study_sessions (
  focus_session_id UUID NOT NULL,
  user_id UUID NOT NULL,
  rhythm ENUM('pomodoro','deep','custom') NOT NULL,
  break_minutes SMALLINT NOT NULL,
  intention VARCHAR(140) NULL,            -- the student's own words; never exported for research
  mood ENUM('calm','energetic','tired','anxious') NULL,
  reflection TINYINT NULL,                -- 1 to 5, after the session
  subject_id UUID NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (focus_session_id),
  KEY idx_study_sessions_user (user_id, created_at),
  CONSTRAINT chk_study_reflection CHECK (reflection IS NULL OR reflection BETWEEN 1 AND 5),
  CONSTRAINT fk_study_focus FOREIGN KEY (focus_session_id) REFERENCES focus_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_study_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_study_subject FOREIGN KEY (subject_id) REFERENCES subjects(id)
) {{T}};
