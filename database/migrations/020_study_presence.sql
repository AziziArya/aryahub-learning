-- Study room, "studying together": a keyed hash and a time, nothing that names an account. Rows are deleted after a few
-- minutes. Additive only.
CREATE TABLE study_presence (
  token CHAR(64) NOT NULL,
  seen_at DATETIME(3) NOT NULL,
  PRIMARY KEY (token),
  KEY idx_study_presence_seen (seen_at)
) {{T}};
