import type { Db } from '../../db/index.ts';
import { randomToken, sha256 } from '../../lib/crypto.ts';
import { uuidv7 } from '../../lib/ids.ts';
import { nowIso } from '../../lib/time.ts';
import { writeSecurityEvent } from '../audit/audit.ts';

export type DeviceType = 'desktop' | 'mobile' | 'tablet' | 'unknown';
export type ParsedUserAgent = { deviceType: DeviceType; browser: string; os: string };

/** Coarse classification only. Deliberately not a fingerprint (spec s.14, s.109). */
export function parseUserAgent(ua: string | undefined): ParsedUserAgent {
  const s = ua ?? '';
  const deviceType: DeviceType = !s
    ? 'unknown'
    : /iPad|Tablet/i.test(s) || (/Android/i.test(s) && !/Mobile/i.test(s))
      ? 'tablet'
      : /Mobi|iPhone|Android/i.test(s)
        ? 'mobile'
        : 'desktop';
  const browser = /Edg\//.test(s) ? 'Edge' : /OPR\/|Opera/.test(s) ? 'Opera' : /Firefox\/|FxiOS/.test(s) ? 'Firefox'
    : /Chrome\/|CriOS/.test(s) ? 'Chrome' : /Safari\//.test(s) ? 'Safari' : 'Other';
  // Order matters: iOS and Android UAs also mention "Mac OS X" / "Linux".
  const os = /iPhone|iPad|iPod/.test(s) ? 'iOS' : /Android/.test(s) ? 'Android' : /Windows/.test(s) ? 'Windows'
    : /CrOS/.test(s) ? 'ChromeOS' : /Mac OS X|Macintosh/.test(s) ? 'macOS' : /Linux/.test(s) ? 'Linux' : 'Other';
  return { deviceType, browser, os };
}

const COOKIE_SHAPE = /^[A-Za-z0-9_-]{32,128}$/;

export type DeviceResult = { deviceId: string; cookieValue: string; status: 'recognized' | 'flagged' | 'revoked'; isNew: boolean };

/**
 * Policy (spec s.205): the first `maxRecognized` devices are normal; further new devices are flagged for admin
 * review but NOT blocked. Only an explicit admin revocation blocks a device.
 */
export function registerDevice(db: Db, userId: string, cookie: string | undefined, userAgent: string | undefined, maxRecognized: number): DeviceResult {
  const cookieValue = cookie && COOKIE_SHAPE.test(cookie) ? cookie : randomToken(32);
  const hash = sha256(cookieValue);
  const now = nowIso();
  const ua = parseUserAgent(userAgent);

  const existing = db.prepare('SELECT id, status FROM devices WHERE user_id = ? AND identifier_hash = ?').get(userId, hash) as
    | { id: string; status: DeviceResult['status'] } | undefined;
  if (existing) {
    db.prepare('UPDATE devices SET last_seen_at = ?, device_type = ?, browser_family = ?, operating_system = ? WHERE id = ?')
      .run(now, ua.deviceType, ua.browser, ua.os, existing.id);
    return { deviceId: existing.id, cookieValue, status: existing.status, isNew: false };
  }

  const { n } = db.prepare("SELECT COUNT(*) AS n FROM devices WHERE user_id = ? AND status = 'recognized'").get(userId) as { n: number };
  const status = n < maxRecognized ? 'recognized' : 'flagged';
  const id = uuidv7();
  db.prepare(
    `INSERT INTO devices (id, user_id, identifier_hash, device_type, browser_family, operating_system, first_seen_at, last_seen_at, status)
     VALUES (?,?,?,?,?,?,?,?,?)`,
  ).run(id, userId, hash, ua.deviceType, ua.browser, ua.os, now, now, status);
  if (status === 'flagged') writeSecurityEvent(db, { userId, deviceId: id, type: 'device_flagged', metadata: { recognizedCount: n } });
  return { deviceId: id, cookieValue, status, isNew: true };
}
