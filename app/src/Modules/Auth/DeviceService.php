<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Core\Clock;
use AryaHub\Core\Crypto;
use AryaHub\Database\Database;
use AryaHub\Core\Ids;
use AryaHub\Modules\Audit\AuditLog;

final class DeviceService
{
    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    /** Coarse classification only. Deliberately not a fingerprint. @return array{type: string, browser: string, os: string} */
    public static function parseUserAgent(?string $ua): array
    {
        $s = $ua ?? '';
        $type = $s === '' ? 'unknown'
            : (preg_match('/iPad|Tablet/i', $s) || (stripos($s, 'Android') !== false && stripos($s, 'Mobile') === false) ? 'tablet'
            : (preg_match('/Mobi|iPhone|Android/i', $s) ? 'mobile' : 'desktop'));
        $browser = str_contains($s, 'Edg/') ? 'Edge' : (preg_match('#OPR/|Opera#', $s) ? 'Opera' : (preg_match('#Firefox/|FxiOS#', $s) ? 'Firefox'
            : (preg_match('#Chrome/|CriOS#', $s) ? 'Chrome' : (str_contains($s, 'Safari/') ? 'Safari' : 'Other'))));
        // Order matters: iOS and Android user agents also mention "Mac OS X" / "Linux".
        $os = preg_match('/iPhone|iPad|iPod/', $s) ? 'iOS' : (str_contains($s, 'Android') ? 'Android' : (str_contains($s, 'Windows') ? 'Windows'
            : (str_contains($s, 'CrOS') ? 'ChromeOS' : (preg_match('/Mac OS X|Macintosh/', $s) ? 'macOS' : (str_contains($s, 'Linux') ? 'Linux' : 'Other')))));
        return ['type' => $type, 'browser' => $browser, 'os' => $os];
    }

    /**
     * Policy: the first $maxRecognized devices are normal; further new devices are flagged for admin review but NOT blocked.
     * Only an explicit admin revocation blocks a device.
     * @return array{deviceId: string, cookie: string, status: string, isNew: bool}
     */
    public function register(string $userId, ?string $cookie, ?string $userAgent, int $maxRecognized): array
    {
        $value = ($cookie !== null && preg_match('/^[A-Za-z0-9_-]{32,128}$/', $cookie)) ? $cookie : Crypto::token(32);
        $hash = Crypto::sha256($value);
        $now = Clock::db();
        $ua = self::parseUserAgent($userAgent);

        $existing = $this->db->one('SELECT id, status FROM devices WHERE user_id = ? AND identifier_hash = ?', [$userId, $hash]);
        if ($existing !== null) {
            $this->db->exec('UPDATE devices SET last_seen_at = ?, device_type = ?, browser_family = ?, operating_system = ? WHERE id = ?',
                [$now, $ua['type'], $ua['browser'], $ua['os'], $existing['id']]);
            return ['deviceId' => $existing['id'], 'cookie' => $value, 'status' => $existing['status'], 'isNew' => false];
        }
        $n = (int) $this->db->value("SELECT COUNT(*) FROM devices WHERE user_id = ? AND status = 'recognized'", [$userId]);
        $status = $n < $maxRecognized ? 'recognized' : 'flagged';
        $id = Ids::uuidv7();
        $this->db->exec('INSERT INTO devices (id, user_id, identifier_hash, device_type, browser_family, operating_system, first_seen_at, last_seen_at, status) VALUES (?,?,?,?,?,?,?,?,?)',
            [$id, $userId, $hash, $ua['type'], $ua['browser'], $ua['os'], $now, $now, $status]);
        if ($status === 'flagged') {
            $this->audit->security($userId, 'device_flagged', $id, ['recognizedCount' => $n]);
        }
        return ['deviceId' => $id, 'cookie' => $value, 'status' => $status, 'isNew' => true];
    }
}
