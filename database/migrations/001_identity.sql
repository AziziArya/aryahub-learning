-- Identity, devices, sessions, security & audit. Statements are separated by lines containing only "-- @@".
CREATE TABLE users (
  id             UUID NOT NULL,
  analytics_id   UUID NOT NULL,
  email          VARCHAR(254) NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,
  display_name   VARCHAR(60) NOT NULL,
  avatar_ref     VARCHAR(255) NULL,
  role           ENUM('student','admin') NOT NULL DEFAULT 'student',
  account_status ENUM('active','suspended','disabled','pending') NOT NULL DEFAULT 'active',
  created_at     DATETIME(3) NOT NULL,
  updated_at     DATETIME(3) NOT NULL,
  last_login_at  DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_analytics (analytics_id),
  KEY idx_users_role (role),
  KEY idx_users_status (account_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE user_preferences (
  user_id                   UUID NOT NULL,
  language                  VARCHAR(10) NOT NULL DEFAULT 'en',
  timezone                  VARCHAR(64) NOT NULL DEFAULT 'UTC',
  notification_preferences  JSON NOT NULL DEFAULT '{}',
  appearance_preferences    JSON NOT NULL DEFAULT '{}',
  accessibility_preferences JSON NOT NULL DEFAULT '{}',
  onboarding_completed_at   DATETIME(3) NULL,
  updated_at                DATETIME(3) NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE user_groups (
  id          UUID NOT NULL,
  name        VARCHAR(100) NOT NULL,
  description TEXT NULL,
  status      ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at  DATETIME(3) NOT NULL,
  updated_at  DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE group_memberships (
  id        UUID NOT NULL,
  group_id  UUID NOT NULL,
  user_id   UUID NOT NULL,
  role      ENUM('member') NOT NULL DEFAULT 'member',
  status    ENUM('active','removed') NOT NULL DEFAULT 'active',
  joined_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_membership (group_id, user_id),
  KEY idx_memberships_user (user_id),
  CONSTRAINT fk_mem_group FOREIGN KEY (group_id) REFERENCES user_groups(id),
  CONSTRAINT fk_mem_user  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE devices (
  id               UUID NOT NULL,
  user_id          UUID NOT NULL,
  identifier_hash  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  device_type      ENUM('desktop','mobile','tablet','unknown') NOT NULL,
  browser_family   VARCHAR(40) NULL,
  operating_system VARCHAR(40) NULL,
  first_seen_at    DATETIME(3) NOT NULL,
  last_seen_at     DATETIME(3) NOT NULL,
  status           ENUM('recognized','flagged','revoked') NOT NULL DEFAULT 'recognized',
  PRIMARY KEY (id),
  UNIQUE KEY uq_device_user_hash (user_id, identifier_hash),
  KEY idx_devices_status (status),
  CONSTRAINT fk_devices_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE sessions (
  id           UUID NOT NULL,
  user_id      UUID NOT NULL,
  device_id    UUID NOT NULL,
  token_hash   CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at   DATETIME(3) NOT NULL,
  last_seen_at DATETIME(3) NOT NULL,
  expires_at   DATETIME(3) NOT NULL,
  revoked_at   DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sessions_token (token_hash),
  KEY idx_sessions_user (user_id, revoked_at),
  KEY idx_sessions_device (device_id),
  CONSTRAINT fk_sessions_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
  CONSTRAINT fk_sessions_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE password_reset_tokens (
  id         UUID NOT NULL,
  user_id    UUID NOT NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(3) NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  used_at    DATETIME(3) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_reset_token (token_hash),
  KEY idx_reset_user (user_id),
  CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE security_events (
  id         UUID NOT NULL,
  user_id    UUID NULL,
  device_id  UUID NULL,
  event_type ENUM('login_failed','login_blocked','device_flagged','device_revoked','device_restored',
                  'password_changed','password_reset_requested','password_reset_completed','session_revoked') NOT NULL,
  metadata   JSON NOT NULL DEFAULT '{}',
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_security_user (user_id, created_at),
  KEY idx_security_type (event_type, created_at),
  CONSTRAINT fk_sec_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE SET NULL,
  CONSTRAINT fk_sec_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- @@
CREATE TABLE audit_log (
  id            UUID NOT NULL,
  actor_user_id UUID NULL,
  action        VARCHAR(100) NOT NULL,
  entity_type   VARCHAR(50) NOT NULL,
  entity_id     VARCHAR(64) NULL,
  metadata      JSON NOT NULL DEFAULT '{}',
  created_at    DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_audit_actor (actor_user_id, created_at),
  KEY idx_audit_entity (entity_type, entity_id),
  CONSTRAINT fk_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
