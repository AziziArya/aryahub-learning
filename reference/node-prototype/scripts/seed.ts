// DEVELOPMENT ONLY demo accounts. Refuses to run in production so demo credentials can never ship.
import { loadConfig } from '../src/config.ts';
import { openDatabase } from '../src/db/index.ts';
import { runMigrations } from '../src/db/migrate.ts';
import { provisionUser } from '../src/modules/auth/service.ts';

const config = loadConfig();
if (config.isProduction) { console.error('Refusing to seed demo data in production.'); process.exit(1); }
const db = openDatabase(config.databasePath);
runMigrations(db);
const PASSWORD = 'demo-passphrase-2026';
const people = [
  { email: 'admin@demo.test', displayName: 'Demo Admin', role: 'admin' as const },
  { email: 'student1@demo.test', displayName: 'Demo Student One', role: 'student' as const },
  { email: 'student2@demo.test', displayName: 'Demo Student Two', role: 'student' as const },
];
for (const p of people) {
  const r = await provisionUser(db, config, { ...p, password: PASSWORD });
  console.log(`${r.created ? 'created' : 'exists '}  ${p.email}  (${p.role})`);
}
console.log(`\nDEMO ONLY - all demo accounts use password: ${PASSWORD}`);
console.log('Content seed (subjects, assignments, quizzes) arrives with the learning milestone.');
db.close();
