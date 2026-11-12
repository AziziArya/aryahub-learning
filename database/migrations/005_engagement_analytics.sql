-- Gamification, feedback, analytics. XP is an append-only ledger; idempotency_key makes retried requests safe.
CREATE TABLE xp_events (
  id UUID NOT NULL, user_id UUID NOT NULL, amount INT NOT NULL,
  source_type VARCHAR(50) NOT NULL, source_id VARCHAR(64) NULL, reason VARCHAR(100) NOT NULL,
  idempotency_key VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_xp_idem (idempotency_key), KEY idx_xp_user (user_id, created_at),
  CONSTRAINT chk_xp_amount CHECK (amount <> 0),
  CONSTRAINT fk_xp_user FOREIGN KEY (user_id) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE badges (
  id UUID NOT NULL, code VARCHAR(60) NOT NULL, name VARCHAR(100) NOT NULL, description VARCHAR(500) NOT NULL,
  icon_ref VARCHAR(255) NULL,
  category ENUM('learning','consistency','creation','exploration','challenge') NOT NULL,
  criteria JSON NOT NULL DEFAULT '{}',
  status ENUM('active','retired') NOT NULL DEFAULT 'active', created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_badge_code (code)
) {{T}};
-- @@
CREATE TABLE user_badges (
  id UUID NOT NULL, user_id UUID NOT NULL, badge_id UUID NOT NULL,
  awarded_at DATETIME(3) NOT NULL, metadata JSON NOT NULL DEFAULT '{}',
  PRIMARY KEY (id), UNIQUE KEY uq_user_badge (user_id, badge_id),
  CONSTRAINT fk_ub_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_ub_badge FOREIGN KEY (badge_id) REFERENCES badges(id)
) {{T}};
-- @@
CREATE TABLE user_streaks (
  user_id UUID NOT NULL, current_streak INT NOT NULL DEFAULT 0, longest_streak INT NOT NULL DEFAULT 0,
  last_activity_date DATE NULL, updated_at DATETIME(3) NOT NULL,   -- cache only; activity history is the source of truth
  PRIMARY KEY (user_id),
  CONSTRAINT fk_streak_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE challenges (
  id UUID NOT NULL, title VARCHAR(200) NOT NULL, description TEXT NULL,
  challenge_type VARCHAR(50) NOT NULL, target INT NOT NULL,
  config JSON NOT NULL DEFAULT '{}',
  start_at DATETIME(3) NOT NULL, end_at DATETIME(3) NOT NULL,
  status ENUM('draft','active','ended','archived') NOT NULL DEFAULT 'draft',
  reward_xp INT NOT NULL DEFAULT 0,
  created_by UUID NOT NULL, created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT chk_ch_target CHECK (target > 0), CONSTRAINT chk_ch_reward CHECK (reward_xp >= 0), CONSTRAINT chk_ch_dates CHECK (end_at > start_at),
  CONSTRAINT fk_ch_creator FOREIGN KEY (created_by) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE challenge_participations (
  id UUID NOT NULL, challenge_id UUID NOT NULL, user_id UUID NOT NULL,
  progress INT NOT NULL DEFAULT 0,
  status ENUM('active','completed','abandoned') NOT NULL DEFAULT 'active',
  started_at DATETIME(3) NOT NULL, completed_at DATETIME(3) NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_participation (challenge_id, user_id),
  CONSTRAINT chk_cp_progress CHECK (progress >= 0),
  CONSTRAINT fk_cp_ch FOREIGN KEY (challenge_id) REFERENCES challenges(id),
  CONSTRAINT fk_cp_user FOREIGN KEY (user_id) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE feedback (
  id UUID NOT NULL, user_id UUID NOT NULL,
  category ENUM('bug','content','quiz','design','feature_request','community','other') NOT NULL,
  title VARCHAR(200) NOT NULL, message TEXT NOT NULL,
  related_type VARCHAR(50) NULL, related_id VARCHAR(64) NULL,
  status ENUM('open','reviewing','resolved','dismissed') NOT NULL DEFAULT 'open',
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, reviewed_at DATETIME(3) NULL, reviewed_by UUID NULL,
  PRIMARY KEY (id), KEY idx_feedback_status (status),
  CONSTRAINT fk_fb_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_fb_rev  FOREIGN KEY (reviewed_by) REFERENCES users(id)
) {{T}};
-- @@
-- Append-only. user_id has no cascade: history must survive. session_id is not an FK because sessions are purged.
CREATE TABLE analytics_events (
  id UUID NOT NULL, user_id UUID NULL, session_id UUID NULL,
  event_name VARCHAR(60) NOT NULL, occurred_at DATETIME(3) NOT NULL,
  entity_type VARCHAR(50) NULL, entity_id VARCHAR(64) NULL,
  metadata JSON NOT NULL DEFAULT '{}',
  source ENUM('server','client') NOT NULL DEFAULT 'server',
  application_version VARCHAR(20) NULL,
  idempotency_key VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_event_idem (idempotency_key),
  KEY idx_events_user_time (user_id, occurred_at), KEY idx_events_name_time (event_name, occurred_at), KEY idx_events_entity (entity_type, entity_id),
  CONSTRAINT fk_ev_user FOREIGN KEY (user_id) REFERENCES users(id)
) {{T}};
