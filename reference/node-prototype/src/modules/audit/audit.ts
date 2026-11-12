import type { Db } from '../../db/index.ts';
import { uuidv7 } from '../../lib/ids.ts';
import { nowIso } from '../../lib/time.ts';

export function writeAudit(db: Db, a: { actorUserId: string | null; action: string; entityType: string; entityId?: string; metadata?: Record<string, unknown> }): void {
  db.prepare('INSERT INTO audit_log (id, actor_user_id, action, entity_type, entity_id, metadata, created_at) VALUES (?,?,?,?,?,?,?)').run(
    uuidv7(), a.actorUserId, a.action, a.entityType, a.entityId ?? null, JSON.stringify(a.metadata ?? {}), nowIso(),
  );
}

export type SecurityEventType =
  | 'login_failed' | 'login_blocked' | 'device_flagged' | 'device_revoked' | 'device_restored'
  | 'password_changed' | 'password_reset_requested' | 'password_reset_completed' | 'session_revoked';

/** Security events never store IP addresses or attempted emails (privacy by design, spec s.15). */
export function writeSecurityEvent(db: Db, e: { userId: string | null; deviceId?: string | null; type: SecurityEventType; metadata?: Record<string, unknown> }): void {
  db.prepare('INSERT INTO security_events (id, user_id, device_id, event_type, metadata, created_at) VALUES (?,?,?,?,?,?)').run(
    uuidv7(), e.userId, e.deviceId ?? null, e.type, JSON.stringify(e.metadata ?? {}), nowIso(),
  );
}
