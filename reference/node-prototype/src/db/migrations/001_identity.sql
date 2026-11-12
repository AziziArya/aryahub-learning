-- Identity, devices, sessions, security & audit. (spec s.103-110, s.211)
CREATE TABLE users (
  id              TEXT PRIMARY KEY,
  analytics_id    TEXT NOT NULL UNIQUE,            -- pseudonymous id used in analytics exports (s.266)
  email           TEXT NOT NULL UNIQUE,            -- stored lowercase by the application
  password_hash   TEXT NOT NULL,
  display_name    TEXT NOT NULL,
  avatar_ref      TEXT,
  role            TEXT NOT NULL DEFAULT 'student' CHECK (role IN ('student','admin')),
  account_status  TEXT NOT NULL DEFAULT 'active' CHECK (account_status IN ('active','suspended','disabled','pending')),
  created_at      TEXT NOT NULL,
  updated_at      TEXT NOT NULL,
  last_login_at   TEXT
);
CREATE INDEX idx_users_role ON users(role);
CREATE INDEX idx_users_status ON users(account_status);

CREATE TABLE user_preferences (
  user_id                   TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  language                  TEXT NOT NULL DEFAULT 'en',
  timezone                  TEXT NOT NULL DEFAULT 'UTC',
  notification_preferences  TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(notification_preferences)),
  appearance_preferences    TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(appearance_preferences)),
  accessibility_preferences TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(accessibility_preferences)),
  onboarding_completed_at   TEXT,
  updated_at                TEXT NOT NULL
);

-- Groups exist from day one so a second class never needs a schema rewrite (s.106).
CREATE TABLE groups (
  id          TEXT PRIMARY KEY,
  name        TEXT NOT NULL UNIQUE,
  description TEXT,
  status      TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
  created_at  TEXT NOT NULL,
  updated_at  TEXT NOT NULL
);
CREATE TABLE group_memberships (
  id         TEXT PRIMARY KEY,
  group_id   TEXT NOT NULL REFERENCES groups(id),
  user_id    TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  role       TEXT NOT NULL DEFAULT 'member' CHECK (role IN ('member')),
  status     TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','removed')),
  joined_at  TEXT NOT NULL,
  UNIQUE (group_id, user_id)
);
CREATE INDEX idx_memberships_user ON group_memberships(user_id);

-- Device = a browser profile seen for a user. Identified by a random cookie, never a fingerprint (s.109).
CREATE TABLE devices (
  id                 TEXT PRIMARY KEY,
  user_id            TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  identifier_hash    TEXT NOT NULL,                -- sha256 of the device cookie value
  device_type        TEXT NOT NULL CHECK (device_type IN ('desktop','mobile','tablet','unknown')),
  browser_family     TEXT,
  operating_system   TEXT,
  first_seen_at      TEXT NOT NULL,
  last_seen_at       TEXT NOT NULL,
  status             TEXT NOT NULL DEFAULT 'recognized' CHECK (status IN ('recognized','flagged','revoked')),
  UNIQUE (user_id, identifier_hash)
);
CREATE INDEX idx_devices_user ON devices(user_id);
CREATE INDEX idx_devices_status ON devices(status);

-- Session = one login on one device. Status is derived from revoked_at / expires_at to avoid a redundant column going stale.
CREATE TABLE sessions (
  id           TEXT PRIMARY KEY,
  user_id      TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  device_id    TEXT NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
  token_hash   TEXT NOT NULL UNIQUE,               -- sha256 of the cookie token; raw token is never stored
  created_at   TEXT NOT NULL,
  last_seen_at TEXT NOT NULL,
  expires_at   TEXT NOT NULL,
  revoked_at   TEXT
);
CREATE INDEX idx_sessions_user ON sessions(user_id, revoked_at);

CREATE TABLE password_reset_tokens (
  id          TEXT PRIMARY KEY,
  user_id     TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  token_hash  TEXT NOT NULL UNIQUE,
  created_at  TEXT NOT NULL,
  expires_at  TEXT NOT NULL,
  used_at     TEXT
);
CREATE INDEX idx_reset_user ON password_reset_tokens(user_id);

-- Security data is kept apart from learning analytics (s.148). No IP addresses are stored.
CREATE TABLE security_events (
  id          TEXT PRIMARY KEY,
  user_id     TEXT REFERENCES users(id) ON DELETE SET NULL,
  device_id   TEXT REFERENCES devices(id) ON DELETE SET NULL,
  event_type  TEXT NOT NULL CHECK (event_type IN
              ('login_failed','login_blocked','device_flagged','device_revoked','device_restored',
               'password_changed','password_reset_requested','password_reset_completed','session_revoked')),
  metadata    TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(metadata)),
  created_at  TEXT NOT NULL
);
CREATE INDEX idx_security_user ON security_events(user_id, created_at);
CREATE INDEX idx_security_type ON security_events(event_type, created_at);

-- Administrative actions (s.211). Distinct from learning analytics.
CREATE TABLE audit_log (
  id             TEXT PRIMARY KEY,
  actor_user_id  TEXT REFERENCES users(id) ON DELETE SET NULL,
  action         TEXT NOT NULL,
  entity_type    TEXT NOT NULL,
  entity_id      TEXT,
  metadata       TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(metadata)),
  created_at     TEXT NOT NULL
);
CREATE INDEX idx_audit_actor ON audit_log(actor_user_id, created_at);
CREATE INDEX idx_audit_entity ON audit_log(entity_type, entity_id);
