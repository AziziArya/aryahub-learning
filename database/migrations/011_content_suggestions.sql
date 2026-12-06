-- Students' suggestions and corrections for the content they see. message and admin_note are free text written by people: they are
-- shown only to their author and to administrators, and are never copied into analytics events, the audit log or an export.
-- The application accepts rows only once this migration is listed in schema_migrations, so code can be uploaded before it runs.
CREATE TABLE content_suggestions (
  id UUID NOT NULL, user_id UUID NOT NULL,
  target_type ENUM('general','assignment','exam','resource','quiz') NOT NULL,
  target_id UUID NULL,
  kind ENUM('missing','wrong','outdated','suggestion') NOT NULL,
  message VARCHAR(1000) NOT NULL,
  status ENUM('new','accepted','applied','rejected') NOT NULL DEFAULT 'new',
  admin_note VARCHAR(500) NULL,
  reviewed_by UUID NULL, reviewed_at DATETIME(3) NULL,
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), KEY idx_suggestions_status (status, created_at), KEY idx_suggestions_user (user_id, created_at),
  CONSTRAINT fk_sug_user     FOREIGN KEY (user_id)     REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_sug_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id)
) {{T}};
