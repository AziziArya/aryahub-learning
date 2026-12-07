-- Temporary passwords set by the administrator (the platform sends no e-mail). A row means: the account's current password is a
-- temporary one, it stops working at expires_at, and the person must choose a new password before doing anything else.
-- The password itself is never stored here (only its hash, in users.password_hash, like any password).
-- The application offers the feature only once this migration is listed in schema_migrations, so code can be uploaded before it runs.
CREATE TABLE temporary_passwords (
  user_id UUID NOT NULL,
  expires_at DATETIME(3) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_temp_pw_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
