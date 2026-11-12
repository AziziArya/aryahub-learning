import type { FastifyInstance } from 'fastify';
import { z } from 'zod';
import { AppError, notFound } from '../../lib/errors.ts';
import { nowIso } from '../../lib/time.ts';
import { requireAdmin } from '../../plugins/guards.ts';
import { writeAudit, writeSecurityEvent } from '../audit/audit.ts';
import { revokeSessions } from '../auth/service.ts';
import { idParam } from '../auth/schemas.ts';

const listQuery = z.object({
  q: z.string().trim().max(100).optional(),
  page: z.coerce.number().int().min(1).default(1),
  pageSize: z.coerce.number().int().min(1).max(100).default(25),
});
const patchUserBody = z.object({
  role: z.enum(['student', 'admin']).optional(),
  accountStatus: z.enum(['active', 'suspended', 'disabled']).optional(),
}).strict().refine((v) => Object.keys(v).length > 0, 'Nothing to update.');
const deviceListQuery = z.object({ status: z.enum(['recognized', 'flagged', 'revoked']).optional() });
const patchDeviceBody = z.object({ status: z.enum(['recognized', 'revoked']) }).strict();

export async function adminRoutes(app: FastifyInstance) {
  const { db } = app;
  // Every admin route is guarded server-side; hiding UI is never the control (spec s.13, s.220).
  app.addHook('preHandler', async (req) => { requireAdmin(req); });

  app.get('/admin/users', async (req) => {
    const { q, page, pageSize } = listQuery.parse(req.query);
    const like = q ? `%${q.replace(/[\\%_]/g, (c) => '\\' + c)}%` : null;
    const where = like ? "WHERE (u.email LIKE @like ESCAPE '\\' OR u.display_name LIKE @like ESCAPE '\\')" : '';
    const total = (db.prepare(`SELECT COUNT(*) AS n FROM users u ${where}`).get(like ? { like } : {}) as { n: number }).n;
    const rows = db.prepare(
      `SELECT u.id, u.email, u.display_name, u.role, u.account_status, u.created_at, u.last_login_at,
              (SELECT COUNT(*) FROM devices d WHERE d.user_id = u.id) AS device_count,
              (SELECT COUNT(*) FROM devices d WHERE d.user_id = u.id AND d.status = 'flagged') AS flagged_device_count
         FROM users u ${where} ORDER BY u.created_at DESC LIMIT @limit OFFSET @offset`,
    ).all({ ...(like ? { like } : {}), limit: pageSize, offset: (page - 1) * pageSize }) as Record<string, unknown>[];
    return {
      total, page, pageSize,
      users: rows.map((r) => ({
        id: r.id, email: r.email, displayName: r.display_name, role: r.role, accountStatus: r.account_status,
        createdAt: r.created_at, lastLoginAt: r.last_login_at, deviceCount: r.device_count, flaggedDeviceCount: r.flagged_device_count,
      })),
    };
  });

  app.patch('/admin/users/:id', async (req) => {
    const actor = requireAdmin(req);
    const { id } = idParam.parse(req.params);
    const patch = patchUserBody.parse(req.body);
    // Prevents the last admin from locking themselves (and everyone) out by accident.
    if (id === actor.user.id) throw new AppError(403, 'CANNOT_MODIFY_SELF', 'Ask another administrator to change your own role or status.');
    const before = db.prepare('SELECT role, account_status FROM users WHERE id = ?').get(id) as { role: string; account_status: string } | undefined;
    if (!before) throw notFound('User not found.');

    db.transaction(() => {
      const now = nowIso();
      if (patch.role && patch.role !== before.role) {
        db.prepare('UPDATE users SET role = ?, updated_at = ? WHERE id = ?').run(patch.role, now, id);
        writeAudit(db, { actorUserId: actor.user.id, action: 'user.role_changed', entityType: 'user', entityId: id, metadata: { from: before.role, to: patch.role } });
      }
      if (patch.accountStatus && patch.accountStatus !== before.account_status) {
        db.prepare('UPDATE users SET account_status = ?, updated_at = ? WHERE id = ?').run(patch.accountStatus, now, id);
        if (patch.accountStatus !== 'active') revokeSessions(db, id);
        writeAudit(db, { actorUserId: actor.user.id, action: 'user.status_changed', entityType: 'user', entityId: id, metadata: { from: before.account_status, to: patch.accountStatus } });
      }
    })();
    const u = db.prepare('SELECT id, email, display_name, role, account_status FROM users WHERE id = ?').get(id) as Record<string, string>;
    return { user: { id: u.id, email: u.email, displayName: u.display_name, role: u.role, accountStatus: u.account_status } };
  });

  app.get('/admin/devices', async (req) => {
    const { status } = deviceListQuery.parse(req.query);
    const rows = db.prepare(
      `SELECT d.id, d.status, d.device_type, d.browser_family, d.operating_system, d.first_seen_at, d.last_seen_at,
              u.id AS user_id, u.email, u.display_name
         FROM devices d JOIN users u ON u.id = d.user_id
        WHERE (@status IS NULL OR d.status = @status) ORDER BY d.last_seen_at DESC LIMIT 200`,
    ).all({ status: status ?? null }) as Record<string, string>[];
    return {
      devices: rows.map((r) => ({
        id: r.id, status: r.status, type: r.device_type, browser: r.browser_family, os: r.operating_system,
        firstSeenAt: r.first_seen_at, lastSeenAt: r.last_seen_at, user: { id: r.user_id, email: r.email, displayName: r.display_name },
      })),
    };
  });

  app.patch('/admin/devices/:id', async (req) => {
    const actor = requireAdmin(req);
    const { id } = idParam.parse(req.params);
    const { status } = patchDeviceBody.parse(req.body);
    const dev = db.prepare('SELECT user_id, status FROM devices WHERE id = ?').get(id) as { user_id: string; status: string } | undefined;
    if (!dev) throw notFound('Device not found.');
    db.transaction(() => {
      db.prepare('UPDATE devices SET status = ? WHERE id = ?').run(status, id);
      if (status === 'revoked') db.prepare('UPDATE sessions SET revoked_at = ? WHERE device_id = ? AND revoked_at IS NULL').run(nowIso(), id);
      writeSecurityEvent(db, { userId: dev.user_id, deviceId: id, type: status === 'revoked' ? 'device_revoked' : 'device_restored' });
      writeAudit(db, { actorUserId: actor.user.id, action: `device.${status}`, entityType: 'device', entityId: id, metadata: { from: dev.status } });
    })();
    return { device: { id, status } };
  });
}
