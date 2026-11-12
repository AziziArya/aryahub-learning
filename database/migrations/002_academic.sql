-- Subjects, topics, assignments, exams, resources. "{{T}}" expands to ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci.
CREATE TABLE subjects (
  id UUID NOT NULL, name VARCHAR(150) NOT NULL, description TEXT NULL,
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_subjects_name (name)
) {{T}};
-- @@
CREATE TABLE topics (
  id UUID NOT NULL, subject_id UUID NOT NULL, name VARCHAR(150) NOT NULL, description TEXT NULL,
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_topics (subject_id, name),
  CONSTRAINT fk_topics_subject FOREIGN KEY (subject_id) REFERENCES subjects(id)
) {{T}};
-- @@
CREATE TABLE assignments (
  id UUID NOT NULL,
  title VARCHAR(200) NOT NULL, description TEXT NULL,
  subject_id UUID NULL, topic_id UUID NULL, group_id UUID NULL,   -- group_id NULL = platform-wide
  created_by UUID NOT NULL,
  assigned_at DATETIME(3) NULL, due_at DATETIME(3) NULL,
  status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  visibility ENUM('group','platform') NOT NULL DEFAULT 'group',
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, archived_at DATETIME(3) NULL,
  PRIMARY KEY (id), KEY idx_assignments_due (due_at), KEY idx_assignments_status (status),
  CONSTRAINT fk_asg_subject FOREIGN KEY (subject_id) REFERENCES subjects(id),
  CONSTRAINT fk_asg_topic   FOREIGN KEY (topic_id)   REFERENCES topics(id),
  CONSTRAINT fk_asg_group   FOREIGN KEY (group_id)   REFERENCES user_groups(id),
  CONSTRAINT fk_asg_creator FOREIGN KEY (created_by) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE assignment_user_states (
  id UUID NOT NULL, user_id UUID NOT NULL, assignment_id UUID NOT NULL,
  status ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started',
  started_at DATETIME(3) NULL, completed_at DATETIME(3) NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), UNIQUE KEY uq_asg_state (user_id, assignment_id),
  CONSTRAINT fk_aus_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_aus_asg  FOREIGN KEY (assignment_id) REFERENCES assignments(id)
) {{T}};
-- @@
CREATE TABLE exams (
  id UUID NOT NULL,
  title VARCHAR(200) NOT NULL, description TEXT NULL,
  subject_id UUID NULL, topic_id UUID NULL, group_id UUID NULL,
  exam_at DATETIME(3) NOT NULL, duration_minutes INT NULL,
  created_by UUID NOT NULL,
  status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  visibility ENUM('group','platform') NOT NULL DEFAULT 'group',
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id), KEY idx_exams_at (exam_at),
  CONSTRAINT chk_exam_duration CHECK (duration_minutes IS NULL OR duration_minutes > 0),
  CONSTRAINT fk_exam_subject FOREIGN KEY (subject_id) REFERENCES subjects(id),
  CONSTRAINT fk_exam_topic   FOREIGN KEY (topic_id)   REFERENCES topics(id),
  CONSTRAINT fk_exam_group   FOREIGN KEY (group_id)   REFERENCES user_groups(id),
  CONSTRAINT fk_exam_creator FOREIGN KEY (created_by) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE resources (
  id UUID NOT NULL,
  title VARCHAR(200) NOT NULL, description TEXT NULL,
  resource_type ENUM('pdf','presentation','document','image','link','text','other') NOT NULL,
  subject_id UUID NULL, topic_id UUID NULL, group_id UUID NULL,
  created_by UUID NOT NULL,
  visibility ENUM('group','platform') NOT NULL DEFAULT 'group',
  status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
  storage_reference VARCHAR(255) NULL,   -- opaque key under storage/uploads; never a public URL
  external_url VARCHAR(2048) NULL,
  created_at DATETIME(3) NOT NULL, updated_at DATETIME(3) NOT NULL, archived_at DATETIME(3) NULL,
  PRIMARY KEY (id), KEY idx_resources_subject (subject_id),
  CONSTRAINT chk_resource_source CHECK (storage_reference IS NOT NULL OR external_url IS NOT NULL OR resource_type = 'text'),
  CONSTRAINT fk_res_subject FOREIGN KEY (subject_id) REFERENCES subjects(id),
  CONSTRAINT fk_res_topic   FOREIGN KEY (topic_id)   REFERENCES topics(id),
  CONSTRAINT fk_res_group   FOREIGN KEY (group_id)   REFERENCES user_groups(id),
  CONSTRAINT fk_res_creator FOREIGN KEY (created_by) REFERENCES users(id)
) {{T}};
-- @@
CREATE TABLE resource_assignments (
  resource_id UUID NOT NULL, assignment_id UUID NOT NULL, PRIMARY KEY (resource_id, assignment_id),
  CONSTRAINT fk_ra_res FOREIGN KEY (resource_id) REFERENCES resources(id),
  CONSTRAINT fk_ra_asg FOREIGN KEY (assignment_id) REFERENCES assignments(id)
) {{T}};
-- @@
CREATE TABLE resource_exams (
  resource_id UUID NOT NULL, exam_id UUID NOT NULL, PRIMARY KEY (resource_id, exam_id),
  CONSTRAINT fk_re_res  FOREIGN KEY (resource_id) REFERENCES resources(id),
  CONSTRAINT fk_re_exam FOREIGN KEY (exam_id) REFERENCES exams(id)
) {{T}};
-- @@
CREATE TABLE exam_assignments (
  exam_id UUID NOT NULL, assignment_id UUID NOT NULL, PRIMARY KEY (exam_id, assignment_id),
  CONSTRAINT fk_ea_exam FOREIGN KEY (exam_id) REFERENCES exams(id),
  CONSTRAINT fk_ea_asg  FOREIGN KEY (assignment_id) REFERENCES assignments(id)
) {{T}};
