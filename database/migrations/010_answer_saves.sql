-- Answer history for research (D3). quiz_answers keeps only the latest answer per question; answer_saves keeps every accepted
-- save, append-only, so answer changes and time on question can be studied. It never holds short-answer text: option_ids is set
-- only for choice questions. visible_ms is the time the question was on screen since its previous save, as reported by the quiz
-- player and capped by the server; NULL when the client sent none (old clients, the submit batch).
-- The application records rows only once this migration is listed in schema_migrations, so code can be uploaded before it runs.
CREATE TABLE answer_saves (
  id UUID NOT NULL, attempt_id UUID NOT NULL, question_id UUID NOT NULL,
  seq INT NOT NULL,
  action ENUM('set','change','clear') NOT NULL,
  option_ids JSON NULL,
  visible_ms INT NULL,
  source ENUM('autosave','submit') NOT NULL,
  saved_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_answer_save_seq (attempt_id, seq), KEY idx_answer_saves_time (saved_at),
  CONSTRAINT chk_as_seq CHECK (seq >= 1),
  CONSTRAINT chk_as_visible CHECK (visible_ms IS NULL OR visible_ms >= 0),
  CONSTRAINT fk_as_attempt  FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id),
  CONSTRAINT fk_as_question FOREIGN KEY (question_id) REFERENCES questions(id)
) {{T}};
