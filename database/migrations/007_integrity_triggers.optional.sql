-- OPTIONAL migration: database-level immutability of published quiz versions.
-- Needs the TRIGGER privilege, and on hosts with binary logging also SUPER or log_bin_trust_function_creators=1.
-- If the host refuses, the runner records the feature as "unavailable" and the application-level guard stays the only enforcement.
-- Retried on every migrate run until it succeeds. Idempotent (DROP IF EXISTS first).
DROP TRIGGER IF EXISTS trg_versions_frozen_update;
-- @@
CREATE TRIGGER trg_versions_frozen_update BEFORE UPDATE ON quiz_versions FOR EACH ROW
BEGIN
  IF OLD.published_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_versions_frozen_delete;
-- @@
CREATE TRIGGER trg_versions_frozen_delete BEFORE DELETE ON quiz_versions FOR EACH ROW
BEGIN
  IF OLD.published_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_questions_frozen_insert;
-- @@
CREATE TRIGGER trg_questions_frozen_insert BEFORE INSERT ON questions FOR EACH ROW
BEGIN
  IF (SELECT published_at FROM quiz_versions WHERE id = NEW.quiz_version_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_questions_frozen_update;
-- @@
CREATE TRIGGER trg_questions_frozen_update BEFORE UPDATE ON questions FOR EACH ROW
BEGIN
  IF (SELECT published_at FROM quiz_versions WHERE id = OLD.quiz_version_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_questions_frozen_delete;
-- @@
CREATE TRIGGER trg_questions_frozen_delete BEFORE DELETE ON questions FOR EACH ROW
BEGIN
  IF (SELECT published_at FROM quiz_versions WHERE id = OLD.quiz_version_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_options_frozen_insert;
-- @@
CREATE TRIGGER trg_options_frozen_insert BEFORE INSERT ON question_options FOR EACH ROW
BEGIN
  IF (SELECT v.published_at FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE q.id = NEW.question_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_options_frozen_update;
-- @@
CREATE TRIGGER trg_options_frozen_update BEFORE UPDATE ON question_options FOR EACH ROW
BEGIN
  IF (SELECT v.published_at FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE q.id = OLD.question_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_options_frozen_delete;
-- @@
CREATE TRIGGER trg_options_frozen_delete BEFORE DELETE ON question_options FOR EACH ROW
BEGIN
  IF (SELECT v.published_at FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE q.id = OLD.question_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
