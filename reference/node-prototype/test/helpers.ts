import type { FastifyInstance } from 'fastify';
import { buildApp } from '../src/app.ts';
import { loadConfig } from '../src/config.ts';
import { openDatabase, type Db } from '../src/db/index.ts';
import { runMigrations } from '../src/db/migrate.ts';
import type { Mailer } from '../src/modules/auth/mailer.ts';

export const INVITE = 'invite-123';
export const PASSWORD = 'correct horse battery';

export async function makeApp(env: Record<string, string> = {}) {
  const config = loadConfig({
    NODE_ENV: 'test', PASSWORD_HASH_COST_LOG2: '10', RATE_LIMIT_ENABLED: 'false', LOG_LEVEL: 'silent',
    REGISTRATION_INVITE_CODE: INVITE, ...env,
  });
  const db = openDatabase(':memory:');
  runMigrations(db);
  const sent: { to: string; link: string }[] = [];
  const mailer: Mailer = { async sendPasswordReset(to, link) { sent.push({ to, link }); } };
  const app = await buildApp({ config, db, mailer });
  return { app, db, config, sent };
}

type Res = { status: number; body: any; headers: Record<string, unknown> };

/** A browser stand-in: keeps its own cookie jar so two Clients behave like two devices. */
export class Client {
  jar = new Map<string, string>();
  app: FastifyInstance;
  ua: string;
  constructor(app: FastifyInstance, ua = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/120.0 Safari/537.36') { this.app = app; this.ua = ua; }

  async call(method: 'GET' | 'POST' | 'PATCH' | 'DELETE', url: string, body?: unknown, headers: Record<string, string> = {}): Promise<Res> {
    const cookie = [...this.jar].map(([k, v]) => `${k}=${v}`).join('; ');
    const res = await this.app.inject({
      method, url, headers: { 'user-agent': this.ua, ...(cookie ? { cookie } : {}), ...headers },
      ...(body !== undefined ? { payload: body as object } : {}),
    });
    for (const c of res.cookies) {
      if (!c.value || c.maxAge === 0) this.jar.delete(c.name); else this.jar.set(c.name, c.value);
    }
    let parsed: any = null;
    try { parsed = res.body ? JSON.parse(res.body) : null; } catch { parsed = res.body; }
    return { status: res.statusCode, body: parsed, headers: res.headers };
  }
  get = (u: string) => this.call('GET', u);
  post = (u: string, b?: unknown, h?: Record<string, string>) => this.call('POST', u, b ?? {}, h);
  patch = (u: string, b: unknown) => this.call('PATCH', u, b);
  del = (u: string) => this.call('DELETE', u);

  async register(email: string, name = 'Test User', password = PASSWORD) {
    return this.post('/api/auth/register', { email, password, displayName: name, inviteCode: INVITE });
  }
  login = (email: string, password = PASSWORD) => this.post('/api/auth/login', { email, password });
}

export function promote(db: Db, email: string) {
  db.prepare("UPDATE users SET role = 'admin' WHERE email = ?").run(email);
}
export const userId = (db: Db, email: string) => (db.prepare('SELECT id FROM users WHERE email = ?').get(email) as { id: string }).id;
export const count = (db: Db, sql: string, ...args: unknown[]) => (db.prepare(sql).get(...args) as { n: number }).n;
