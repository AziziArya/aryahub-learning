// Usage: ADMIN_PASSWORD='...' npm run admin:create -w server -- admin@yourdomain.com "Display Name"
// The password comes from the environment (not argv) so it does not land in shell history or process listings.
import { loadConfig } from '../src/config.ts';
import { openDatabase } from '../src/db/index.ts';
import { runMigrations } from '../src/db/migrate.ts';
import { provisionUser } from '../src/modules/auth/service.ts';

const [email, displayName = 'Administrator'] = process.argv.slice(2);
const password = process.env.ADMIN_PASSWORD;
if (!email || !password) {
  console.error('Usage: ADMIN_PASSWORD=... npm run admin:create -w server -- <email> [display name]');
  process.exit(1);
}
const config = loadConfig();
const db = openDatabase(config.databasePath);
runMigrations(db);
const r = await provisionUser(db, config, { email, password, displayName, role: 'admin' });
console.log(r.created ? `Created admin ${email}.` : `${email} already existed; role set to admin (password unchanged).`);
db.close();
