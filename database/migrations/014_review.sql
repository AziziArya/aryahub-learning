-- Mistake notebook with spaced repetition, and each student's own on/off switch and daily limit. Additive only.
CREATE TABLE review_items (
  user_id UUID NOT NULL,
  question_id UUID NOT NULL,
  source ENUM('quiz','flashcard') NOT NULL,
  box TINYINT NOT NULL DEFAULT 0,
  lapses INT NOT NULL DEFAULT 0,
  due_at DATETIME(3) NOT NULL,
  created_at DATETIME(3) NOT NULL,
  last_reviewed_at DATETIME(3) NULL,
  PRIMARY KEY (user_id, question_id),
  KEY idx_review_due (user_id, due_at),
  CONSTRAINT chk_review_box CHECK (box BETWEEN 0 AND 4),
  CONSTRAINT fk_review_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_review_question FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE review_prefs (
  user_id UUID NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  daily_cap INT NOT NULL DEFAULT 20,
  updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT chk_review_cap CHECK (daily_cap BETWEEN 5 AND 100),
  CONSTRAINT fk_review_prefs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
