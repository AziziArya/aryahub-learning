-- Personal workspace: tasks, notes, goals, focus sessions. (spec s.131-136)
CREATE TABLE tasks (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  title TEXT NOT NULL CHECK (length(trim(title)) > 0), description TEXT,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','in_progress','completed','cancelled')),
  priority TEXT NOT NULL DEFAULT 'normal' CHECK (priority IN ('low','normal','high')),
  due_at TEXT, completed_at TEXT,
  source_type TEXT NOT NULL DEFAULT 'manual' CHECK (source_type IN ('manual','assignment','exam','quiz','resource','goal')),
  source_id TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  CHECK ((status = 'completed') = (completed_at IS NOT NULL)),
  CHECK (source_type = 'manual' OR source_id IS NOT NULL)
);
CREATE INDEX idx_tasks_user_status ON tasks(user_id, status);
CREATE INDEX idx_tasks_due ON tasks(user_id, due_at);

CREATE TABLE notes (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  title TEXT NOT NULL, content TEXT NOT NULL DEFAULT '',
  subject_id TEXT REFERENCES subjects(id),
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, archived_at TEXT
);
CREATE INDEX idx_notes_user ON notes(user_id);
-- Optional associations (s.60): never mandatory.
CREATE TABLE note_links (
  note_id TEXT NOT NULL REFERENCES notes(id) ON DELETE CASCADE,
  entity_type TEXT NOT NULL CHECK (entity_type IN ('resource','assignment','exam','quiz','task')),
  entity_id TEXT NOT NULL,
  PRIMARY KEY (note_id, entity_type, entity_id)
);

CREATE TABLE goals (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  title TEXT NOT NULL, description TEXT,
  target_value REAL NOT NULL CHECK (target_value > 0), current_value REAL NOT NULL DEFAULT 0 CHECK (current_value >= 0), unit TEXT,
  start_at TEXT, end_at TEXT,
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','completed','cancelled','expired')),
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE INDEX idx_goals_user ON goals(user_id, status);

-- Focus time is only what the student explicitly started (s.23, s.268). Tab-open time is never recorded here.
CREATE TABLE focus_sessions (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  timer_type TEXT NOT NULL CHECK (timer_type IN ('focus_25','focus_50','short_break','long_break','custom')),
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','paused','completed','cancelled','interrupted')),
  planned_seconds INTEGER NOT NULL CHECK (planned_seconds > 0),
  focus_seconds INTEGER NOT NULL DEFAULT 0 CHECK (focus_seconds >= 0),   -- actual running time, excluding pauses
  started_at TEXT NOT NULL, last_resumed_at TEXT, ended_at TEXT,
  task_id TEXT REFERENCES tasks(id) ON DELETE SET NULL,
  quiz_id TEXT REFERENCES quizzes(id),
  assignment_id TEXT REFERENCES assignments(id),
  resource_id TEXT REFERENCES resources(id),
  goal_id TEXT REFERENCES goals(id) ON DELETE SET NULL,
  created_at TEXT NOT NULL,
  CHECK ((status IN ('completed','cancelled','interrupted')) = (ended_at IS NOT NULL))
);
CREATE INDEX idx_focus_user ON focus_sessions(user_id, started_at);
-- One live (active/paused) session per user at a time.
CREATE UNIQUE INDEX uq_focus_one_live ON focus_sessions(user_id) WHERE status IN ('active','paused');
