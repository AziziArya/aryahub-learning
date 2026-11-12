-- Gamification, feedback, analytics events. (spec s.137-148, s.264)
-- XP is an append-only ledger; totals are derived. idempotency_key makes retries safe (s.147).
CREATE TABLE xp_events (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id),
  amount INTEGER NOT NULL CHECK (amount <> 0),
  source_type TEXT NOT NULL, source_id TEXT, reason TEXT NOT NULL,
  idempotency_key TEXT NOT NULL UNIQUE,
  created_at TEXT NOT NULL
);
CREATE INDEX idx_xp_user ON xp_events(user_id, created_at);

CREATE TABLE badges (
  id TEXT PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, description TEXT NOT NULL,
  icon_ref TEXT, category TEXT NOT NULL CHECK (category IN ('learning','consistency','creation','exploration','challenge')),
  criteria TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(criteria)),
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','retired')), created_at TEXT NOT NULL
);
CREATE TABLE user_badges (
  id TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id), badge_id TEXT NOT NULL REFERENCES badges(id),
  awarded_at TEXT NOT NULL, metadata TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(metadata)),
  UNIQUE (user_id, badge_id)
);

-- Cache only; the source of truth is the activity history (s.140).
CREATE TABLE user_streaks (
  user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  current_streak INTEGER NOT NULL DEFAULT 0, longest_streak INTEGER NOT NULL DEFAULT 0,
  last_activity_date TEXT, updated_at TEXT NOT NULL
);

CREATE TABLE challenges (
  id TEXT PRIMARY KEY, title TEXT NOT NULL, description TEXT,
  challenge_type TEXT NOT NULL, target INTEGER NOT NULL CHECK (target > 0),
  config TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(config)),
  start_at TEXT NOT NULL, end_at TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','active','ended','archived')),
  reward_xp INTEGER NOT NULL DEFAULT 0 CHECK (reward_xp >= 0),
  created_by TEXT NOT NULL REFERENCES users(id), created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  CHECK (end_at > start_at)
);
CREATE TABLE challenge_participations (
  id TEXT PRIMARY KEY, challenge_id TEXT NOT NULL REFERENCES challenges(id), user_id TEXT NOT NULL REFERENCES users(id),
  progress INTEGER NOT NULL DEFAULT 0 CHECK (progress >= 0),
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','completed','abandoned')),
  started_at TEXT NOT NULL, completed_at TEXT,
  UNIQUE (challenge_id, user_id)
);

CREATE TABLE feedback (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id),
  category TEXT NOT NULL CHECK (category IN ('bug','content','quiz','design','feature_request','community','other')),
  title TEXT NOT NULL, message TEXT NOT NULL,
  related_type TEXT, related_id TEXT,
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','reviewing','resolved','dismissed')),
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, reviewed_at TEXT, reviewed_by TEXT REFERENCES users(id)
);
CREATE INDEX idx_feedback_status ON feedback(status);

-- Append-only product/learning events. user_id is RESTRICTed: history must survive (s.153-155).
-- Frequently filtered fields are real columns; only truly variable detail goes in metadata (s.145).
CREATE TABLE analytics_events (
  id TEXT PRIMARY KEY,
  user_id TEXT REFERENCES users(id),
  session_id TEXT,                       -- not an FK: sessions get purged, events must remain
  event_name TEXT NOT NULL,
  occurred_at TEXT NOT NULL,
  entity_type TEXT, entity_id TEXT,
  metadata TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(metadata)),
  source TEXT NOT NULL DEFAULT 'server' CHECK (source IN ('server','client')),
  application_version TEXT,
  idempotency_key TEXT UNIQUE
);
CREATE INDEX idx_events_user_time ON analytics_events(user_id, occurred_at);
CREATE INDEX idx_events_name_time ON analytics_events(event_name, occurred_at);
CREATE INDEX idx_events_entity ON analytics_events(entity_type, entity_id);
