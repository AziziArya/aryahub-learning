-- Study room, living world: saved sound mixes, and which plant a room session grows. Whether it grew or withered is read
-- from focus_sessions, never stored. Additive only.
CREATE TABLE study_mixes (
  id UUID NOT NULL,
  user_id UUID NOT NULL,
  name VARCHAR(40) NOT NULL,
  levels TEXT NOT NULL,                   -- JSON: channel => 1..100
  updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_study_mix_name (user_id, name),
  CONSTRAINT fk_study_mix_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE study_plants (
  focus_session_id UUID NOT NULL,
  user_id UUID NOT NULL,
  species VARCHAR(20) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (focus_session_id),
  KEY idx_study_plants_user (user_id, created_at),
  CONSTRAINT fk_study_plant_focus FOREIGN KEY (focus_session_id) REFERENCES focus_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_study_plant_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
