import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Client, INVITE, PASSWORD, count, makeApp, promote, userId } from './helpers.ts';

test('register creates an account, a session, and httpOnly cookies; password is stored hashed', async () => {
  const { app, db } = await makeApp();
  const c = new Client(app);
  const r = await c.register('ada@example.test', 'Ada');
  assert.equal(r.status, 201);
  assert.equal(r.body.user.email, 'ada@example.test');
  assert.equal(r.body.user.role, 'student');
  assert.equal('passwordHash' in r.body.user || 'password_hash' in r.body.user, false);
  const setCookie = ([] as string[]).concat(r.headers['set-cookie'] as string[]).join('\n');
  assert.match(setCookie, /ah_session=.*HttpOnly/i);
  assert.match(setCookie, /SameSite=Lax/i);

  const me = await c.get('/api/auth/me');
  assert.equal(me.status, 200);
  assert.equal(me.body.user.displayName, 'Ada');

  const row = db.prepare('SELECT password_hash FROM users WHERE email = ?').get('ada@example.test') as { password_hash: string };
  assert.ok(row.password_hash.startsWith('scrypt$'));
  assert.ok(!row.password_hash.includes(PASSWORD));
  // Raw session token must not be stored.
  const tok = c.jar.get('ah_session')!;
  assert.equal(count(db, 'SELECT COUNT(*) AS n FROM sessions WHERE token_hash = ?', tok), 0);
});

test('registration requires the invite code, rejects duplicates, weak passwords, and mass-assignment of role', async () => {
  const { app } = await makeApp();
  const c = new Client(app);
  const noInvite = await c.post('/api/auth/register', { email: 'a@example.test', password: PASSWORD, displayName: 'A' });
  assert.equal(noInvite.status, 403);
  const wrong = await c.post('/api/auth/register', { email: 'a@example.test', password: PASSWORD, displayName: 'A', inviteCode: 'nope' });
  assert.equal(wrong.status, 403);

  assert.equal((await new Client(app).register('dup@example.test')).status, 201);
  const dup = await new Client(app).register('DUP@example.test');
  assert.equal(dup.status, 409);
  assert.equal(dup.body.error.code, 'EMAIL_TAKEN');

  const short = await new Client(app).post('/api/auth/register', { email: 's@example.test', password: 'short', displayName: 'S', inviteCode: INVITE });
  assert.equal(short.status, 400);
  assert.equal(short.body.error.code, 'VALIDATION_ERROR');
  const common = await new Client(app).post('/api/auth/register', { email: 'c@example.test', password: 'password123', displayName: 'C', inviteCode: INVITE });
  assert.equal(common.body.error.code, 'WEAK_PASSWORD');

  const escalate = await new Client(app).post('/api/auth/register', { email: 'e@example.test', password: PASSWORD, displayName: 'E', inviteCode: INVITE, role: 'admin' });
  assert.equal(escalate.status, 400, 'unknown fields (e.g. role) must be rejected, not silently accepted');
});

test('login: wrong password and unknown email are indistinguishable; logout kills the session', async () => {
  const { app } = await makeApp();
  await new Client(app).register('lin@example.test');
  const c = new Client(app);
  const bad = await c.login('lin@example.test', 'wrong password here');
  const unknown = await c.login('ghost@example.test');
  assert.equal(bad.status, 401);
  assert.equal(unknown.status, 401);
  assert.deepEqual(bad.body, unknown.body);

  assert.equal((await c.login('lin@example.test')).status, 200);
  const stolen = new Map(c.jar);
  assert.equal((await c.post('/api/auth/logout')).status, 204);
  assert.equal((await c.get('/api/auth/me')).status, 401);
  const replay = new Client(app); replay.jar = stolen;
  assert.equal((await replay.get('/api/auth/me')).status, 401, 'a copied cookie must not work after logout');
});

test('failed-login throttle blocks further attempts on the account, even with the right password', async () => {
  const { app } = await makeApp();
  await new Client(app).register('thr@example.test');
  const c = new Client(app);
  for (let i = 0; i < 10; i++) assert.equal((await c.login('thr@example.test', 'bad password number ' + i)).status, 401);
  const blocked = await c.login('thr@example.test');
  assert.equal(blocked.status, 429);
  assert.equal(blocked.body.error.code, 'TOO_MANY_ATTEMPTS');
});

test('authorization: unauthenticated 401, student 403, admin 200 on admin routes; role is read from the database', async () => {
  const { app, db } = await makeApp();
  const anon = new Client(app);
  assert.equal((await anon.get('/api/admin/users')).status, 401);

  const student = new Client(app);
  await student.register('stu@example.test');
  assert.equal((await student.get('/api/admin/users')).status, 403);
  assert.equal((await student.get('/api/admin/devices')).status, 403);
  assert.equal((await student.patch(`/api/admin/users/${userId(db, 'stu@example.test')}`, { role: 'admin' })).status, 403);
  assert.equal((db.prepare("SELECT role FROM users WHERE email='stu@example.test'").get() as { role: string }).role, 'student');

  const admin = new Client(app);
  await admin.register('boss@example.test');
  promote(db, 'boss@example.test');
  const list = await admin.get('/api/admin/users?q=stu');
  assert.equal(list.status, 200);
  assert.equal(list.body.total, 1);

  // Demotion takes effect on the very next request, no re-login needed.
  db.prepare("UPDATE users SET role='student' WHERE email='boss@example.test'").run();
  assert.equal((await admin.get('/api/admin/users')).status, 403);
});

test('admin actions: cannot modify self, suspension kills sessions, changes are audited', async () => {
  const { app, db } = await makeApp();
  const admin = new Client(app); await admin.register('boss@example.test'); promote(db, 'boss@example.test');
  const stu = new Client(app); await stu.register('stu@example.test');
  const stuId = userId(db, 'stu@example.test');

  const self = await admin.patch(`/api/admin/users/${userId(db, 'boss@example.test')}`, { accountStatus: 'suspended' });
  assert.equal(self.status, 403);
  assert.equal(self.body.error.code, 'CANNOT_MODIFY_SELF');

  assert.equal((await admin.patch(`/api/admin/users/${stuId}`, { accountStatus: 'suspended' })).status, 200);
  assert.equal((await stu.get('/api/auth/me')).status, 401, 'existing session must die on suspension');
  const relog = await new Client(app).login('stu@example.test');
  assert.equal(relog.status, 403);
  assert.equal(relog.body.error.code, 'ACCOUNT_INACTIVE');

  const audit = db.prepare("SELECT action, metadata FROM audit_log WHERE entity_id = ?").all(stuId) as { action: string; metadata: string }[];
  assert.equal(audit.length, 1);
  assert.equal(audit[0]!.action, 'user.status_changed');
  assert.deepEqual(JSON.parse(audit[0]!.metadata), { from: 'active', to: 'suspended' });

  assert.equal((await admin.patch(`/api/admin/users/${stuId}`, { role: 'superuser' })).status, 400);
  assert.equal((await admin.patch(`/api/admin/users/00000000-0000-4000-8000-000000000000`, { role: 'admin' })).status, 404);
});

test('device policy: 2 devices normal, 3rd flagged but allowed, admin can revoke', async () => {
  const { app, db } = await makeApp();
  const admin = new Client(app); await admin.register('boss@example.test'); promote(db, 'boss@example.test');
  const d1 = new Client(app, 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36');
  await d1.register('share@example.test');
  const d2 = new Client(app, 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile Safari/604.1');
  assert.equal((await d2.login('share@example.test')).status, 200);
  const d3 = new Client(app, 'Mozilla/5.0 (Linux; Android 14; Pixel) Mobile Chrome/120.0');
  assert.equal((await d3.login('share@example.test')).status, 200, 'a third device is flagged, not locked out');

  const uid = userId(db, 'share@example.test');
  const rows = db.prepare('SELECT status, device_type, operating_system FROM devices WHERE user_id = ? ORDER BY first_seen_at').all(uid) as { status: string; device_type: string; operating_system: string }[];
  assert.deepEqual(rows.map((r) => r.status), ['recognized', 'recognized', 'flagged']);
  assert.deepEqual(rows.map((r) => r.operating_system), ['Windows', 'iOS', 'Android']);
  assert.equal(rows[1]!.device_type, 'mobile');
  assert.equal(count(db, "SELECT COUNT(*) AS n FROM security_events WHERE user_id = ? AND event_type = 'device_flagged'", uid), 1);

  // Same browser logging in again is not a new device.
  assert.equal((await d3.login('share@example.test')).status, 200);
  assert.equal(count(db, 'SELECT COUNT(*) AS n FROM devices WHERE user_id = ?', uid), 3);

  const flagged = await admin.get('/api/admin/devices?status=flagged');
  assert.equal(flagged.body.devices.length, 1);
  const devId = flagged.body.devices[0].id;
  assert.equal(JSON.stringify(flagged.body).includes('identifier'), false, 'device identifiers must not be exposed');

  assert.equal((await admin.patch(`/api/admin/devices/${devId}`, { status: 'revoked' })).status, 200);
  assert.equal((await d3.get('/api/auth/me')).status, 401, 'revoking a device ends its sessions');
  const blocked = await d3.login('share@example.test');
  assert.equal(blocked.status, 403);
  assert.equal(blocked.body.error.code, 'DEVICE_REVOKED');
  assert.equal((await d1.get('/api/auth/me')).status, 200, 'other devices are unaffected');
});

test('sessions: users see only their own and can revoke only their own', async () => {
  const { app } = await makeApp();
  const a1 = new Client(app); await a1.register('a@example.test');
  const a2 = new Client(app); await a2.login('a@example.test');
  const b = new Client(app); await b.register('b@example.test');

  const list = await a1.get('/api/auth/sessions');
  assert.equal(list.body.sessions.length, 2);
  assert.equal(list.body.sessions.filter((s: any) => s.current).length, 1);

  const bSession = (await b.get('/api/auth/sessions')).body.sessions[0].id;
  assert.equal((await a1.del(`/api/auth/sessions/${bSession}`)).status, 404, "must not be able to revoke someone else's session");
  assert.equal((await b.get('/api/auth/me')).status, 200);

  const other = list.body.sessions.find((s: any) => !s.current).id;
  assert.equal((await a1.del(`/api/auth/sessions/${other}`)).status, 204);
  assert.equal((await a2.get('/api/auth/me')).status, 401);
});

test('CSRF: unsafe requests from a foreign Origin are rejected; our own origin is accepted', async () => {
  const { app, config } = await makeApp();
  const c = new Client(app);
  const evil = await c.call('POST', '/api/auth/register', { email: 'x@example.test', password: PASSWORD, displayName: 'X', inviteCode: INVITE }, { origin: 'https://evil.example' });
  assert.equal(evil.status, 403);
  const ok = await c.call('POST', '/api/auth/register', { email: 'x@example.test', password: PASSWORD, displayName: 'X', inviteCode: INVITE }, { origin: config.appUrl });
  assert.equal(ok.status, 201);
});

test('analytics: auth actions emit exactly one pseudonymous-ready event each', async () => {
  const { app, db } = await makeApp();
  const c = new Client(app);
  await c.register('ev@example.test');
  const uid = userId(db, 'ev@example.test');
  assert.equal(count(db, "SELECT COUNT(*) AS n FROM analytics_events WHERE user_id = ? AND event_name = 'signup_completed'", uid), 1);
  await c.post('/api/auth/logout');
  await c.login('ev@example.test');
  assert.equal(count(db, "SELECT COUNT(*) AS n FROM analytics_events WHERE user_id = ? AND event_name = 'login_completed'", uid), 1);
  assert.equal(count(db, "SELECT COUNT(*) AS n FROM analytics_events WHERE user_id = ? AND event_name = 'logout_completed'", uid), 1);
  // Failed logins are security data, not learning analytics.
  await c.login('ev@example.test', 'nope nope nope nope');
  assert.equal(count(db, "SELECT COUNT(*) AS n FROM analytics_events WHERE event_name = 'login_failed'"), 0);
  assert.equal(count(db, "SELECT COUNT(*) AS n FROM security_events WHERE event_type = 'login_failed'"), 1);
  const ev = db.prepare("SELECT session_id, occurred_at, source FROM analytics_events WHERE event_name = 'login_completed'").get() as { session_id: string; occurred_at: string; source: string };
  assert.ok(ev.session_id && !Number.isNaN(Date.parse(ev.occurred_at)));
  assert.equal(ev.source, 'server');
});

test('password reset: generic response, single-use token, revokes sessions, new password works', async () => {
  const { app, sent } = await makeApp();
  const c = new Client(app); await c.register('rst@example.test');

  const unknown = await new Client(app).post('/api/auth/forgot-password', { email: 'ghost@example.test' });
  assert.equal(unknown.status, 202);
  assert.equal(sent.length, 0, 'no mail for unknown accounts');
  const known = await new Client(app).post('/api/auth/forgot-password', { email: 'rst@example.test' });
  assert.equal(known.status, 202);
  assert.deepEqual(known.body, unknown.body, 'response must not reveal whether the account exists');
  assert.equal(sent.length, 1);
  const token = new URL(sent[0]!.link).searchParams.get('token')!;

  const NEW = 'a brand new passphrase';
  assert.equal((await new Client(app).post('/api/auth/reset-password', { token, password: NEW })).status, 204);
  assert.equal((await new Client(app).post('/api/auth/reset-password', { token, password: 'another passphrase 1' })).status, 400, 'token is single-use');
  assert.equal((await c.get('/api/auth/me')).status, 401, 'old sessions are revoked');
  assert.equal((await new Client(app).login('rst@example.test')).status, 401, 'old password no longer works');
  assert.equal((await new Client(app).login('rst@example.test', NEW)).status, 200);
  assert.equal((await new Client(app).post('/api/auth/reset-password', { token: 'x'.repeat(30), password: NEW })).body.error.code, 'INVALID_RESET_TOKEN');
});

test('change password: needs current password, keeps this session, revokes the others', async () => {
  const { app } = await makeApp();
  const a = new Client(app); await a.register('cp@example.test');
  const b = new Client(app); await b.login('cp@example.test');
  assert.equal((await a.post('/api/auth/change-password', { currentPassword: 'wrong wrong wrong', newPassword: 'a new passphrase 1' })).status, 403);
  assert.equal((await a.post('/api/auth/change-password', { currentPassword: PASSWORD, newPassword: 'a new passphrase 1' })).status, 204);
  assert.equal((await a.get('/api/auth/me')).status, 200);
  assert.equal((await b.get('/api/auth/me')).status, 401);
});

test('profile updates validate input', async () => {
  const { app } = await makeApp();
  const c = new Client(app); await c.register('pf@example.test');
  assert.equal((await c.patch('/api/me', { timezone: 'Mars/Olympus' })).status, 400);
  assert.equal((await c.patch('/api/me', {})).status, 400);
  const ok = await c.patch('/api/me', { timezone: 'Europe/Berlin', displayName: 'New Name', language: 'de' });
  assert.equal(ok.status, 200);
  assert.deepEqual(ok.body.user.preferences, { language: 'de', timezone: 'Europe/Berlin' });
  assert.equal((await new Client(app).patch('/api/me', { displayName: 'x' })).status, 401);
});

test('IP rate limiting engages when enabled', async () => {
  const { app } = await makeApp({ RATE_LIMIT_ENABLED: 'true' });
  const c = new Client(app);
  let last = 0;
  for (let i = 0; i < 6; i++) last = (await c.post('/api/auth/forgot-password', { email: 'a@example.test' })).status;
  assert.equal(last, 429);
});

test('unknown API routes return a JSON 404; malformed JSON returns a 400 without internals', async () => {
  const { app } = await makeApp();
  const nf = await new Client(app).get('/api/nope');
  assert.equal(nf.status, 404);
  assert.equal(nf.body.error.code, 'NOT_FOUND');
  const res = await app.inject({ method: 'POST', url: '/api/auth/login', headers: { 'content-type': 'application/json' }, payload: '{bad json' });
  assert.equal(res.statusCode, 400);
  assert.ok(!res.body.includes('SyntaxError') && !res.body.includes('node_modules'));
});
