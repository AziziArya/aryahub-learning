import { createHash } from 'node:crypto';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import type { Db } from './index.ts';

const MIGRATIONS_DIR = join(dirname(fileURLToPath(import.meta.url)), 'migrations');

export type MigrationResult = { applied: string[]; alreadyApplied: number };

/**
 * Applies pending .sql files in filename order, each in its own transaction.
 * A checksum is stored so an already-applied migration that was edited afterwards is detected
 * (schema changes must be new migrations, never edits - spec s.161).
 */
export function runMigrations(db: Db, dir: string = MIGRATIONS_DIR): MigrationResult {
  db.exec(`CREATE TABLE IF NOT EXISTS schema_migrations (
    name TEXT PRIMARY KEY, checksum TEXT NOT NULL, applied_at TEXT NOT NULL)`);
  const done = new Map(
    (db.prepare('SELECT name, checksum FROM schema_migrations').all() as { name: string; checksum: string }[]).map((r) => [
      r.name,
      r.checksum,
    ]),
  );
  const files = readdirSync(dir).filter((f) => /^\d+_.+\.sql$/.test(f)).sort();
  const applied: string[] = [];

  for (const file of files) {
    const sql = readFileSync(join(dir, file), 'utf8');
    const checksum = createHash('sha256').update(sql).digest('hex');
    const prior = done.get(file);
    if (prior !== undefined) {
      if (prior !== checksum) throw new Error(`Migration ${file} was modified after being applied. Create a new migration instead.`);
      continue;
    }
    db.transaction(() => {
      db.exec(sql);
      db.prepare('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?, ?, ?)').run(
        file,
        checksum,
        new Date().toISOString(),
      );
    })();
    applied.push(file);
  }
  return { applied, alreadyApplied: files.length - applied.length };
}
