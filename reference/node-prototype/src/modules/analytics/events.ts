import type { Db } from '../../db/index.ts';
import { uuidv7 } from '../../lib/ids.ts';
import { nowIso } from '../../lib/time.ts';
import { APP_VERSION } from '../../lib/version.ts';
import type { AnalyticsEventName } from './taxonomy.ts';

export type EventInput = {
  userId: string | null;
  sessionId?: string | null;
  name: AnalyticsEventName;
  entityType?: string;
  entityId?: string;
  metadata?: Record<string, unknown>;
  /** When set, a retry with the same key is ignored instead of double-counted. */
  idempotencyKey?: string;
  source?: 'server' | 'client';
};

/** Records one event. Call inside the same transaction as the state change it describes so they succeed or fail together. */
export function recordEvent(db: Db, e: EventInput): void {
  db.prepare(
    `INSERT OR IGNORE INTO analytics_events
       (id, user_id, session_id, event_name, occurred_at, entity_type, entity_id, metadata, source, application_version, idempotency_key)
     VALUES (?,?,?,?,?,?,?,?,?,?,?)`,
  ).run(
    uuidv7(), e.userId, e.sessionId ?? null, e.name, nowIso(), e.entityType ?? null, e.entityId ?? null,
    JSON.stringify(e.metadata ?? {}), e.source ?? 'server', APP_VERSION, e.idempotencyKey ?? null,
  );
}
