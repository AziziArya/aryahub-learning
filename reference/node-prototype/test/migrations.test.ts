import assert from 'node:assert/strict';
import { test } from 'node:test';
import { openDatabase } from '../src/db/index.ts';
import { runMigrations } from '../src/db/migrate.ts';

const T = '2026-01-01T00:00:00.000Z';

function freshDb() {
  const db = openDatabase(':memory:');
  runMigrations(db);
  return db;
}

function seedUserAndQuiz(db: ReturnType<typeof freshDb>) {
  db.prepare(`INSERT INTO users (id, analytics_id, email, password_hash, display_name, created_at, updated_at) VALUES ('u1','a1','u1@x.test','h','U1',?,?)`).run(T, T);
  db.prepare(`INSERT INTO quizzes (id, title, created_by, quiz_type, created_at, updated_at) VALUES ('q1','Q','u1','official',?,?)`).run(T, T);
  db.prepare(`INSERT INTO quiz_versions (id, quiz_id, version_number, title, created_by, created_at) VALUES ('v1','q1',1,'Q','u1',?)`).run(T);
  db.prepare(`INSERT INTO questions (id, quiz_version_id, question_type, prompt, position) VALUES ('qq1','v1','single_choice','2+2?',0)`).run();
  db.prepare(`INSERT INTO question_options (id, question_id, option_text, position, is_correct) VALUES ('o1','qq1','4',0,1)`).run();
}

test('migrations apply once and are idempotent', () => {
  const db = openDatabase(':memory:');
  const first = runMigrations(db);
  assert.equal(first.applied.length, 5);
  const second = runMigrations(db);
  assert.equal(second.applied.length, 0);
  assert.equal(second.alreadyApplied, 5);
});

test('foreign keys are enforced', () => {
  const db = freshDb();
  assert.throws(() => db.prepare(`INSERT INTO sessions (id,user_id,device_id,token_hash,created_at,last_seen_at,expires_at) VALUES ('s','nope','nope','t',?,?,?)`).run(T, T, T), /FOREIGN KEY/);
});

test('draft quiz versions are editable; published versions are immutable', () => {
  const db = freshDb();
  seedUserAndQuiz(db);
  db.prepare(`UPDATE questions SET prompt = '2+2 = ?' WHERE id = 'qq1'`).run(); // draft: allowed
  db.prepare(`UPDATE quiz_versions SET published_at = ? WHERE id = 'v1'`).run(T);
  assert.throws(() => db.prepare(`UPDATE questions SET prompt = 'changed' WHERE id = 'qq1'`).run(), /immutable/);
  assert.throws(() => db.prepare(`UPDATE question_options SET is_correct = 0 WHERE id = 'o1'`).run(), /immutable/);
  assert.throws(() => db.prepare(`DELETE FROM question_options WHERE id = 'o1'`).run(), /immutable/);
  assert.throws(() => db.prepare(`INSERT INTO questions (id, quiz_version_id, question_type, prompt, position) VALUES ('qq2','v1','true_false','x',1)`).run(), /immutable/);
  assert.throws(() => db.prepare(`UPDATE quiz_versions SET title = 'x' WHERE id = 'v1'`).run(), /immutable/);
});

test('only one in-progress attempt per user and version; submitted attempts must carry a score', () => {
  const db = freshDb();
  seedUserAndQuiz(db);
  db.prepare(`UPDATE quiz_versions SET published_at = ? WHERE id = 'v1'`).run(T);
  const ins = db.prepare(`INSERT INTO quiz_attempts (id, quiz_version_id, user_id, started_at) VALUES (?,'v1','u1',?)`);
  ins.run('a1', T);
  assert.throws(() => ins.run('a2', T), /UNIQUE/);
  db.prepare(`UPDATE quiz_attempts SET status='abandoned' WHERE id='a1'`).run();
  ins.run('a2', T); // allowed again once the first is closed
  assert.throws(() => db.prepare(`UPDATE quiz_attempts SET status='submitted' WHERE id='a2'`).run(), /CHECK/);
  assert.throws(() => db.prepare(`UPDATE quiz_attempts SET status='submitted', submitted_at=?, score=1, percentage=150 WHERE id='a2'`).run(T), /CHECK/);
});

test('only one live focus session per user; completed task requires completed_at', () => {
  const db = freshDb();
  seedUserAndQuiz(db);
  const f = db.prepare(`INSERT INTO focus_sessions (id,user_id,timer_type,planned_seconds,started_at,created_at) VALUES (?,'u1','focus_25',1500,?,?)`);
  f.run('f1', T, T);
  assert.throws(() => f.run('f2', T, T), /UNIQUE/);
  assert.throws(() => db.prepare(`INSERT INTO tasks (id,user_id,title,status,created_at,updated_at) VALUES ('t','u1','x','completed',?,?)`).run(T, T), /CHECK/);
});

test('xp ledger rejects duplicate idempotency keys', () => {
  const db = freshDb();
  seedUserAndQuiz(db);
  const x = db.prepare(`INSERT INTO xp_events (id,user_id,amount,source_type,reason,idempotency_key,created_at) VALUES (?,'u1',10,'quiz_attempt','quiz_completed','k1',?)`);
  x.run('x1', T);
  assert.throws(() => x.run('x2', T), /UNIQUE/);
});
