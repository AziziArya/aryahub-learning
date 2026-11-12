-- Wave 2: community review workflow, leaderboard opt-out, report resolution note.
-- pending_review_version = the draft version waiting for a moderator; the live (published) version keeps serving students meanwhile.
ALTER TABLE quizzes ADD COLUMN pending_review_version INT NULL, ADD COLUMN review_note VARCHAR(500) NULL, ADD COLUMN reviewed_by UUID NULL, ADD COLUMN reviewed_at DATETIME(3) NULL, ADD CONSTRAINT fk_quiz_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id);
-- @@
ALTER TABLE user_preferences ADD COLUMN show_on_leaderboard TINYINT(1) NOT NULL DEFAULT 1;
-- @@
ALTER TABLE quiz_reports ADD COLUMN resolution_note VARCHAR(500) NULL;
