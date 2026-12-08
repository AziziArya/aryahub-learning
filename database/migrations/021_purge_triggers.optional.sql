-- OPTIONAL migration: lets the administrator's permanent deletion remove a published quiz where the triggers of 007 exist.
-- Only the three delete triggers change: they still refuse every delete unless this connection set @aryahub_purge = 1.
-- Same privileges as 007; where 007 is unavailable there is nothing to relax and this one is unavailable too.
DROP TRIGGER IF EXISTS trg_versions_frozen_delete;
-- @@
CREATE TRIGGER trg_versions_frozen_delete BEFORE DELETE ON quiz_versions FOR EACH ROW
BEGIN
  IF COALESCE(@aryahub_purge, 0) <> 1 AND OLD.published_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_questions_frozen_delete;
-- @@
CREATE TRIGGER trg_questions_frozen_delete BEFORE DELETE ON questions FOR EACH ROW
BEGIN
  IF COALESCE(@aryahub_purge, 0) <> 1 AND (SELECT published_at FROM quiz_versions WHERE id = OLD.quiz_version_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
-- @@
DROP TRIGGER IF EXISTS trg_options_frozen_delete;
-- @@
CREATE TRIGGER trg_options_frozen_delete BEFORE DELETE ON question_options FOR EACH ROW
BEGIN
  IF COALESCE(@aryahub_purge, 0) <> 1 AND (SELECT v.published_at FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id WHERE q.id = OLD.question_id) IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'published quiz version is immutable'; END IF;
END;
