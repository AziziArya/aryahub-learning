import { timingSafeEqual } from 'node:crypto';
import type { Config } from '../../config.ts';
import type { Db } from '../../db/index.ts';
import { hashPassword, randomToken, sha256, verifyPassword } from '../../lib/crypto.ts';
import { AppError, badRequest, conflict, forbidden, notFound } from '../../lib/errors.ts';
import { uuidv7 } from '../../lib/ids.ts';
import { addDays, addMinutes, nowIso } from '../../lib/time.ts';
import { recordEvent } from '../analytics/events.ts';
import { writeSecurityEvent } from '../audit/audit.ts';
import { registerDevice } from './devices.ts';
import type { Mailer } from './mailer.ts';

export type SessionUser = { id: string; email: string; displayName: string; role: 'student' | 'admin'; accountStatus: string };
export type AuthContext = { sessionId: string; deviceId: string; user: SessionUser };
export type ClientContext = { deviceCookie?: string | undefined; userAgent?: string | undefined };
export type SessionGrant = { sessionToken: string; deviceCookie: string; user: PublicUser };

export type PublicUser = {
  id: string; email: string; displayName: string; role: 'student' | 'admin'; accountStatus: string;
  createdAt: string; preferences: { language: string; timezone: string };
};

const TOUCH_INTERVAL_MS = 5 * 60_000;
const LOGIN_FAILURE_LIMIT = 10;
const LOGIN_FAILURE_WINDOW_MIN = 15;
const RESET_TOKEN_MINUTES = 60;
const COMMON_PASSWORDS = new Set(['password12', 'password123', '1234567890', 'qwertyuiop', 'iloveyou12', 'letmein123', 'admin12345']);

type UserRow = {
  id: string; email: string; password_hash: string; display_name: string; role: 'student' | 'admin';
  account_status: string; created_at: string; language: string | null; timezone: string | null;
};

const USER_SELECT = `SELECT u.id, u.email, u.password_hash, u.display_name, u.role, u.account_status, u.created_at,
  p.language, p.timezone FROM users u LEFT JOIN user_preferences p ON p.user_id = u.id`;

const toPublic = (r: UserRow): PublicUser => ({
  id: r.id, email: r.email, displayName: r.display_name, role: r.role, accountStatus: r.account_status,
  createdAt: r.created_at, preferences: { language: r.language ?? 'en', timezone: r.timezone ?? 'UTC' },
});

export function assertPasswordAcceptable(password: string, context: { email?: string; displayName?: string }): void {
  const lower = password.toLowerCase();
  if (COMMON_PASSWORDS.has(lower) || /^(.)\1+$/.test(password)) throw badRequest('WEAK_PASSWORD', 'That password is too easy to guess. Choose something less common.');
  if (context.email && lower === context.email.toLowerCase()) throw badRequest('WEAK_PASSWORD', 'Your password cannot be your email address.');
  if (context.displayName && lower === context.displayName.toLowerCase()) throw badRequest('WEAK_PASSWORD', 'Your password cannot be your name.');
}

// Verifying against a dummy hash when the account does not exist keeps response time similar either way.
const dummyHashes = new Map<number, Promise<string>>();
const dummyHash = (cost: number) => {
  let p = dummyHashes.get(cost);
  if (!p) { p = hashPassword('not-a-real-password', cost); dummyHashes.set(cost, p); }
  return p;
};

function constantTimeEquals(a: string, b: string): boolean {
  const ab = Buffer.from(sha256(a)); const bb = Buffer.from(sha256(b));
  return timingSafeEqual(ab, bb);
}

function ensureDefaultGroup(db: Db, name: string): string {
  const row = db.prepare('SELECT id FROM groups WHERE name = ?').get(name) as { id: string } | undefined;
  if (row) return row.id;
  const id = uuidv7(); const now = nowIso();
  db.prepare('INSERT INTO groups (id, name, created_at, updated_at) VALUES (?,?,?,?)').run(id, name, now, now);
  return id;
}

function createSession(db: Db, config: Config, userId: string, deviceId: string): { token: string; id: string } {
  const token = randomToken(32);
  const id = uuidv7(); const now = nowIso();
  const expires = new Date(Math.min(Date.parse(addDays(now, config.sessionIdleDays)), Date.parse(addDays(now, config.sessionMaxDays)))).toISOString();
  db.prepare('INSERT INTO sessions (id, user_id, device_id, token_hash, created_at, last_seen_at, expires_at) VALUES (?,?,?,?,?,?,?)')
    .run(id, userId, deviceId, sha256(token), now, now, expires);
  return { token, id };
}

export function revokeSessions(db: Db, userId: string, exceptSessionId?: string): number {
  const res = db.prepare('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL AND id IS NOT ?')
    .run(nowIso(), userId, exceptSessionId ?? null);
  return res.changes;
}

export async function register(
  db: Db, config: Config,
  input: { email: string; password: string; displayName: string; inviteCode?: string | undefined },
  client: ClientContext,
): Promise<SessionGrant> {
  if (config.registrationInviteCode && !(input.inviteCode && constantTimeEquals(input.inviteCode, config.registrationInviteCode))) {
    throw forbidden('A valid invite code is required to register.');
  }
  assertPasswordAcceptable(input.password, input);
  const passwordHash = await hashPassword(input.password, config.passwordHashCostLog2);

  return db.transaction(() => {
    if (db.prepare('SELECT 1 FROM users WHERE email = ?').get(input.email)) {
      throw conflict('EMAIL_TAKEN', 'An account with this email already exists.');
    }
    const id = uuidv7(); const now = nowIso();
    db.prepare('INSERT INTO users (id, analytics_id, email, password_hash, display_name, created_at, updated_at, last_login_at) VALUES (?,?,?,?,?,?,?,?)')
      .run(id, uuidv7(), input.email, passwordHash, input.displayName, now, now, now);
    db.prepare('INSERT INTO user_preferences (user_id, updated_at) VALUES (?,?)').run(id, now);
    db.prepare('INSERT INTO group_memberships (id, group_id, user_id, joined_at) VALUES (?,?,?,?)')
      .run(uuidv7(), ensureDefaultGroup(db, config.defaultGroupName), id, now);
    const device = registerDevice(db, id, client.deviceCookie, client.userAgent, config.maxRecognizedDevices);
    const session = createSession(db, config, id, device.deviceId);
    recordEvent(db, { userId: id, sessionId: session.id, name: 'signup_completed' });
    const user = toPublic(db.prepare(`${USER_SELECT} WHERE u.id = ?`).get(id) as UserRow);
    return { sessionToken: session.token, deviceCookie: device.cookieValue, user };
  })();
}

export async function login(db: Db, config: Config, input: { email: string; password: string }, client: ClientContext): Promise<SessionGrant> {
  const row = db.prepare(`${USER_SELECT} WHERE u.email = ?`).get(input.email) as UserRow | undefined;

  if (row) {
    const since = addMinutes(nowIso(), -LOGIN_FAILURE_WINDOW_MIN);
    const { n } = db.prepare("SELECT COUNT(*) AS n FROM security_events WHERE user_id = ? AND event_type = 'login_failed' AND created_at > ?").get(row.id, since) as { n: number };
    if (n >= LOGIN_FAILURE_LIMIT) throw new AppError(429, 'TOO_MANY_ATTEMPTS', 'Too many failed sign-in attempts. Wait a few minutes and try again.');
  }

  const ok = await verifyPassword(input.password, row ? row.password_hash : await dummyHash(config.passwordHashCostLog2));
  if (!row || !ok) {
    writeSecurityEvent(db, { userId: row?.id ?? null, type: 'login_failed' });
    throw new AppError(401, 'INVALID_CREDENTIALS', 'Email or password is incorrect.');
  }
  if (row.account_status !== 'active') {
    writeSecurityEvent(db, { userId: row.id, type: 'login_blocked', metadata: { reason: 'account_' + row.account_status } });
    throw new AppError(403, 'ACCOUNT_INACTIVE', 'This account is not active. Contact your administrator.');
  }

  const grant = db.transaction(() => {
    const device = registerDevice(db, row.id, client.deviceCookie, client.userAgent, config.maxRecognizedDevices);
    if (device.status === 'revoked') {
      writeSecurityEvent(db, { userId: row.id, deviceId: device.deviceId, type: 'login_blocked', metadata: { reason: 'device_revoked' } });
      return null; // commit the audit trail, then reject below
    }
    const session = createSession(db, config, row.id, device.deviceId);
    db.prepare('UPDATE users SET last_login_at = ? WHERE id = ?').run(nowIso(), row.id);
    recordEvent(db, { userId: row.id, sessionId: session.id, name: 'login_completed', metadata: { deviceNew: device.isNew } });
    return { sessionToken: session.token, deviceCookie: device.cookieValue, user: toPublic(row) };
  })();
  if (!grant) throw new AppError(403, 'DEVICE_REVOKED', 'This device has been blocked. Contact your administrator.');
  return grant;
}

/** Resolves a session cookie to the caller. Role and status are read fresh each request so admin changes apply immediately. */
export function resolveSession(db: Db, config: Config, token: string): AuthContext | null {
  const r = db.prepare(
    `SELECT s.id AS session_id, s.device_id, s.created_at AS session_created, s.last_seen_at, s.expires_at,
            u.id, u.email, u.display_name, u.role, u.account_status, d.status AS device_status
       FROM sessions s JOIN users u ON u.id = s.user_id JOIN devices d ON d.id = s.device_id
      WHERE s.token_hash = ? AND s.revoked_at IS NULL`,
  ).get(sha256(token)) as
    | { session_id: string; device_id: string; session_created: string; last_seen_at: string; expires_at: string; id: string; email: string; display_name: string; role: 'student' | 'admin'; account_status: string; device_status: string }
    | undefined;
  if (!r) return null;
  const now = Date.now();
  if (Date.parse(r.expires_at) <= now || Date.parse(addDays(r.session_created, config.sessionMaxDays)) <= now) return null;
  if (r.account_status !== 'active' || r.device_status === 'revoked') return null;

  if (now - Date.parse(r.last_seen_at) > TOUCH_INTERVAL_MS) {
    const nowStr = nowIso();
    const nextExpiry = new Date(Math.min(Date.parse(addDays(nowStr, config.sessionIdleDays)), Date.parse(addDays(r.session_created, config.sessionMaxDays)))).toISOString();
    db.prepare('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id = ?').run(nowStr, nextExpiry, r.session_id);
    db.prepare('UPDATE devices SET last_seen_at = ? WHERE id = ?').run(nowStr, r.device_id);
  }
  return { sessionId: r.session_id, deviceId: r.device_id, user: { id: r.id, email: r.email, displayName: r.display_name, role: r.role, accountStatus: r.account_status } };
}

export function logout(db: Db, auth: AuthContext): void {
  db.transaction(() => {
    db.prepare('UPDATE sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL').run(nowIso(), auth.sessionId);
    recordEvent(db, { userId: auth.user.id, sessionId: auth.sessionId, name: 'logout_completed' });
  })();
}

export function getUser(db: Db, userId: string): PublicUser {
  const row = db.prepare(`${USER_SELECT} WHERE u.id = ?`).get(userId) as UserRow | undefined;
  if (!row) throw notFound('Account not found.');
  return toPublic(row);
}

export function updateProfile(db: Db, userId: string, patch: { displayName?: string | undefined; timezone?: string | undefined; language?: string | undefined }): PublicUser {
  db.transaction(() => {
    const now = nowIso();
    if (patch.displayName !== undefined) db.prepare('UPDATE users SET display_name = ?, updated_at = ? WHERE id = ?').run(patch.displayName, now, userId);
    if (patch.timezone !== undefined) db.prepare('UPDATE user_preferences SET timezone = ?, updated_at = ? WHERE user_id = ?').run(patch.timezone, now, userId);
    if (patch.language !== undefined) db.prepare('UPDATE user_preferences SET language = ?, updated_at = ? WHERE user_id = ?').run(patch.language, now, userId);
  })();
  return getUser(db, userId);
}

export function listSessions(db: Db, auth: AuthContext) {
  const rows = db.prepare(
    `SELECT s.id, s.created_at, s.last_seen_at, d.id AS device_id, d.device_type, d.browser_family, d.operating_system, d.status AS device_status
       FROM sessions s JOIN devices d ON d.id = s.device_id
      WHERE s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > ? ORDER BY s.last_seen_at DESC`,
  ).all(auth.user.id, nowIso()) as { id: string; created_at: string; last_seen_at: string; device_id: string; device_type: string; browser_family: string | null; operating_system: string | null; device_status: string }[];
  return rows.map((r) => ({
    id: r.id, current: r.id === auth.sessionId, createdAt: r.created_at, lastSeenAt: r.last_seen_at,
    device: { id: r.device_id, type: r.device_type, browser: r.browser_family, os: r.operating_system, status: r.device_status },
  }));
}

/** Users can only revoke their own sessions; anything else looks like "not found" (no existence leak). */
export function revokeOwnSession(db: Db, auth: AuthContext, sessionId: string): void {
  const res = db.prepare('UPDATE sessions SET revoked_at = ? WHERE id = ? AND user_id = ? AND revoked_at IS NULL').run(nowIso(), sessionId, auth.user.id);
  if (res.changes === 0) throw notFound('Session not found.');
  writeSecurityEvent(db, { userId: auth.user.id, type: 'session_revoked', metadata: { self: sessionId === auth.sessionId } });
}

export async function changePassword(db: Db, config: Config, auth: AuthContext, input: { currentPassword: string; newPassword: string }): Promise<void> {
  const row = db.prepare('SELECT password_hash, email, display_name FROM users WHERE id = ?').get(auth.user.id) as { password_hash: string; email: string; display_name: string };
  if (!(await verifyPassword(input.currentPassword, row.password_hash))) throw new AppError(403, 'WRONG_PASSWORD', 'Your current password is incorrect.');
  assertPasswordAcceptable(input.newPassword, { email: row.email, displayName: row.display_name });
  const hash = await hashPassword(input.newPassword, config.passwordHashCostLog2);
  db.transaction(() => {
    db.prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?').run(hash, nowIso(), auth.user.id);
    const revoked = revokeSessions(db, auth.user.id, auth.sessionId);
    writeSecurityEvent(db, { userId: auth.user.id, deviceId: auth.deviceId, type: 'password_changed', metadata: { otherSessionsRevoked: revoked } });
  })();
}

/** Always succeeds from the caller's point of view so the endpoint cannot be used to discover which emails have accounts. */
export async function requestPasswordReset(db: Db, config: Config, mailer: Mailer, email: string): Promise<void> {
  const user = db.prepare("SELECT id FROM users WHERE email = ? AND account_status = 'active'").get(email) as { id: string } | undefined;
  if (!user) return;
  const token = randomToken(32); const now = nowIso();
  db.transaction(() => {
    db.prepare('UPDATE password_reset_tokens SET used_at = ? WHERE user_id = ? AND used_at IS NULL').run(now, user.id); // only the newest link works
    db.prepare('INSERT INTO password_reset_tokens (id, user_id, token_hash, created_at, expires_at) VALUES (?,?,?,?,?)')
      .run(uuidv7(), user.id, sha256(token), now, addMinutes(now, RESET_TOKEN_MINUTES));
    writeSecurityEvent(db, { userId: user.id, type: 'password_reset_requested' });
  })();
  await mailer.sendPasswordReset(email, `${config.appUrl}/reset-password?token=${token}`);
}

export async function resetPassword(db: Db, config: Config, input: { token: string; password: string }): Promise<void> {
  const invalid = () => new AppError(400, 'INVALID_RESET_TOKEN', 'This reset link is invalid or has expired. Request a new one.');
  const tok = db.prepare(
    `SELECT t.id, t.user_id, u.email, u.display_name FROM password_reset_tokens t JOIN users u ON u.id = t.user_id
      WHERE t.token_hash = ? AND t.used_at IS NULL AND t.expires_at > ? AND u.account_status = 'active'`,
  ).get(sha256(input.token), nowIso()) as { id: string; user_id: string; email: string; display_name: string } | undefined;
  if (!tok) throw invalid();
  assertPasswordAcceptable(input.password, { email: tok.email, displayName: tok.display_name });
  const hash = await hashPassword(input.password, config.passwordHashCostLog2);
  db.transaction(() => {
    // Conditional update makes the token single-use even under concurrent requests.
    const used = db.prepare('UPDATE password_reset_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL').run(nowIso(), tok.id);
    if (used.changes === 0) throw invalid();
    db.prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?').run(hash, nowIso(), tok.user_id);
    revokeSessions(db, tok.user_id);
    writeSecurityEvent(db, { userId: tok.user_id, type: 'password_reset_completed' });
  })();
}

export function purgeExpired(db: Db): void {
  const cutoff = addDays(nowIso(), -7);
  db.prepare('DELETE FROM sessions WHERE expires_at < ? OR revoked_at < ?').run(cutoff, cutoff);
  db.prepare('DELETE FROM password_reset_tokens WHERE expires_at < ?').run(addDays(nowIso(), -1));
}

/** Creates an account without a session. For operator scripts (first admin, demo seed) - not exposed over HTTP. */
export async function provisionUser(
  db: Db, config: Config,
  input: { email: string; password: string; displayName: string; role: 'student' | 'admin' },
): Promise<{ id: string; created: boolean }> {
  const email = input.email.trim().toLowerCase();
  const existing = db.prepare('SELECT id FROM users WHERE email = ?').get(email) as { id: string } | undefined;
  if (existing) {
    db.prepare('UPDATE users SET role = ?, updated_at = ? WHERE id = ?').run(input.role, nowIso(), existing.id);
    return { id: existing.id, created: false };
  }
  if (input.password.length < 10) throw new Error('Password must be at least 10 characters.');
  assertPasswordAcceptable(input.password, { email, displayName: input.displayName });
  const hash = await hashPassword(input.password, config.passwordHashCostLog2);
  const id = uuidv7(); const now = nowIso();
  db.transaction(() => {
    db.prepare('INSERT INTO users (id, analytics_id, email, password_hash, display_name, role, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')
      .run(id, uuidv7(), email, hash, input.displayName, input.role, now, now);
    db.prepare('INSERT INTO user_preferences (user_id, updated_at) VALUES (?,?)').run(id, now);
    db.prepare('INSERT INTO group_memberships (id, group_id, user_id, joined_at) VALUES (?,?,?,?)')
      .run(uuidv7(), ensureDefaultGroup(db, config.defaultGroupName), id, now);
  })();
  return { id, created: true };
}
