-- Invite-code study groups and the admin's weekly challenge. Additive only.
CREATE TABLE study_groups (
  id UUID NOT NULL,
  name VARCHAR(60) NOT NULL,
  code CHAR(8) NOT NULL,
  owner_id UUID NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_study_group_code (code),
  KEY idx_study_groups_owner (owner_id),
  CONSTRAINT fk_sg_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE study_group_members (
  group_id UUID NOT NULL,
  user_id UUID NOT NULL,
  status ENUM('active','removed') NOT NULL DEFAULT 'active',
  joined_at DATETIME(3) NOT NULL,
  PRIMARY KEY (group_id, user_id),
  KEY idx_sgm_user (user_id),
  CONSTRAINT fk_sgm_group FOREIGN KEY (group_id) REFERENCES study_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_sgm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE study_group_quizzes (
  group_id UUID NOT NULL,
  quiz_id UUID NOT NULL,
  added_by UUID NOT NULL,
  added_at DATETIME(3) NOT NULL,
  PRIMARY KEY (group_id, quiz_id),
  CONSTRAINT fk_sgq_group FOREIGN KEY (group_id) REFERENCES study_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_sgq_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id) ON DELETE CASCADE
) {{T}};
-- @@
CREATE TABLE weekly_challenges (
  id UUID NOT NULL,
  quiz_id UUID NOT NULL,
  start_at DATETIME(3) NOT NULL,
  end_at DATETIME(3) NOT NULL,
  created_by UUID NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_weekly_end (end_at),
  CONSTRAINT chk_weekly_dates CHECK (end_at > start_at),
  CONSTRAINT fk_weekly_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id) ON DELETE CASCADE,
  CONSTRAINT fk_weekly_creator FOREIGN KEY (created_by) REFERENCES users(id)
) {{T}};
