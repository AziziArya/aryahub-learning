import { loadConfig } from '../src/config.ts';
import { openDatabase } from '../src/db/index.ts';
import { runMigrations } from '../src/db/migrate.ts';

const config = loadConfig();
const db = openDatabase(config.databasePath);
const result = runMigrations(db);
console.log(`Applied ${result.applied.length} migration(s)${result.applied.length ? ': ' + result.applied.join(', ') : ''}; ${result.alreadyApplied} already up to date.`);
db.close();
