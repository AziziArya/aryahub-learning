import { loadConfig } from './config.ts';
import { buildApp } from './app.ts';
import { openDatabase } from './db/index.ts';
import { runMigrations } from './db/migrate.ts';
import { purgeExpired } from './modules/auth/service.ts';

const config = loadConfig();
const db = openDatabase(config.databasePath);
const migrated = runMigrations(db);
const app = await buildApp({ config, db });
if (migrated.applied.length) app.log.info({ applied: migrated.applied }, 'migrations applied');

purgeExpired(db);
const cleanup = setInterval(() => purgeExpired(db), 6 * 3_600_000);
cleanup.unref();

const shutdown = async (signal: string) => {
  app.log.info({ signal }, 'shutting down');
  clearInterval(cleanup);
  await app.close();
  db.close();
  process.exit(0);
};
process.on('SIGINT', () => void shutdown('SIGINT'));
process.on('SIGTERM', () => void shutdown('SIGTERM'));

await app.listen({ host: config.host, port: config.port });
