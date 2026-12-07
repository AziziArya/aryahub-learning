-- Choices the administrator makes inside the app (for example how student quizzes become public). Additive only.
CREATE TABLE app_settings (
  name VARCHAR(64) NOT NULL,
  value VARCHAR(200) NOT NULL,
  updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (name)
) {{T}};
