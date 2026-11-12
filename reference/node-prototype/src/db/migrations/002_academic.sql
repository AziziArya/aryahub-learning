-- Subjects, topics, assignments, exams, resources. (spec s.111-118)
CREATE TABLE subjects (
  id TEXT PRIMARY KEY, name TEXT NOT NULL UNIQUE, description TEXT,
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE topics (
  id TEXT PRIMARY KEY, subject_id TEXT NOT NULL REFERENCES subjects(id), name TEXT NOT NULL, description TEXT,
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  UNIQUE (subject_id, name)
);

-- group_id NULL = platform-wide; otherwise scoped to one group (s.402).
CREATE TABLE assignments (
  id TEXT PRIMARY KEY,
  title TEXT NOT NULL, description TEXT,
  subject_id TEXT REFERENCES subjects(id), topic_id TEXT REFERENCES topics(id),
  group_id TEXT REFERENCES groups(id),
  created_by TEXT NOT NULL REFERENCES users(id),
  assigned_at TEXT, due_at TEXT,
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','archived')),
  visibility TEXT NOT NULL DEFAULT 'group' CHECK (visibility IN ('group','platform')),
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, archived_at TEXT
);
CREATE INDEX idx_assignments_due ON assignments(due_at);
CREATE INDEX idx_assignments_status ON assignments(status);

-- Platform-level state lives on assignments; per-student state lives here (s.40, s.113).
CREATE TABLE assignment_user_states (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  assignment_id TEXT NOT NULL REFERENCES assignments(id),
  status TEXT NOT NULL DEFAULT 'not_started' CHECK (status IN ('not_started','in_progress','completed')),
  started_at TEXT, completed_at TEXT, updated_at TEXT NOT NULL,
  UNIQUE (user_id, assignment_id)
);

CREATE TABLE exams (
  id TEXT PRIMARY KEY,
  title TEXT NOT NULL, description TEXT,
  subject_id TEXT REFERENCES subjects(id), topic_id TEXT REFERENCES topics(id),
  group_id TEXT REFERENCES groups(id),
  exam_at TEXT NOT NULL, duration_minutes INTEGER CHECK (duration_minutes IS NULL OR duration_minutes > 0),
  created_by TEXT NOT NULL REFERENCES users(id),
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','archived')),
  visibility TEXT NOT NULL DEFAULT 'group' CHECK (visibility IN ('group','platform')),
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE INDEX idx_exams_at ON exams(exam_at);

CREATE TABLE resources (
  id TEXT PRIMARY KEY,
  title TEXT NOT NULL, description TEXT,
  resource_type TEXT NOT NULL CHECK (resource_type IN ('pdf','presentation','document','image','link','text','other')),
  subject_id TEXT REFERENCES subjects(id), topic_id TEXT REFERENCES topics(id),
  group_id TEXT REFERENCES groups(id),
  created_by TEXT NOT NULL REFERENCES users(id),
  visibility TEXT NOT NULL DEFAULT 'group' CHECK (visibility IN ('group','platform')),
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','archived')),
  storage_reference TEXT,           -- opaque key in file storage; never a public URL
  external_url TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, archived_at TEXT,
  CHECK (storage_reference IS NOT NULL OR external_url IS NOT NULL OR resource_type = 'text')
);
CREATE INDEX idx_resources_subject ON resources(subject_id);

-- Explicit many-to-many links (s.115, s.117).
CREATE TABLE resource_assignments (resource_id TEXT NOT NULL REFERENCES resources(id), assignment_id TEXT NOT NULL REFERENCES assignments(id), PRIMARY KEY (resource_id, assignment_id));
CREATE TABLE resource_exams       (resource_id TEXT NOT NULL REFERENCES resources(id), exam_id TEXT NOT NULL REFERENCES exams(id),             PRIMARY KEY (resource_id, exam_id));
CREATE TABLE exam_assignments     (exam_id TEXT NOT NULL REFERENCES exams(id),         assignment_id TEXT NOT NULL REFERENCES assignments(id), PRIMARY KEY (exam_id, assignment_id));
