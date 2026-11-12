-- Records WHY an attempt was finalised: 1 = the deadline (plus grace) had passed, 0 = normal submission.
-- Previously this was inferred from duration >= time limit, which mislabelled a submission made exactly at the limit.
ALTER TABLE quiz_attempts ADD COLUMN timed_out TINYINT(1) NOT NULL DEFAULT 0 AFTER unanswered_count;
