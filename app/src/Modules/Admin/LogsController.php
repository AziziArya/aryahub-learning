<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\ApiController;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

/**
 * Read-only viewers for the audit log and the security events (routes are auth=admin, enforced by the Kernel).
 * Time ranges are half-open, [from, to), in UTC, at most 90 days wide. Metadata is passed through a WHITELIST: a key that is not
 * listed is never returned, so a future action cannot leak something by accident. These queries never select hashes or identifiers.
 */
final class LogsController extends ApiController
{
    public const MAX_RANGE_DAYS = 90;
    private const DEFAULT_RANGE_DAYS = 30;
    private const AUDIT_META = ['from', 'to', 'fields', 'sets', 'type', 'target', 'version', 'creator', 'status', 'format', 'rows'];
    private const SECURITY_META = ['recognizedCount', 'reason', 'otherSessionsRevoked', 'self'];
    private const SECURITY_TYPES = ['login_failed', 'login_blocked', 'device_flagged', 'device_revoked', 'device_restored', 'password_changed', 'password_reset_requested', 'password_reset_completed', 'session_revoked'];

    public function __construct(private readonly Database $db) {}

    /** @return array{0: string, 1: string} [from, to) in database format */
    private static function range(array $q): array
    {
        $to = isset($q['to']) ? self::time((string) $q['to'], 'to') : Clock::db(Clock::now()->setTime(0, 0)->modify('+1 day'));
        $from = isset($q['from']) ? self::time((string) $q['from'], 'from') : Clock::plus('-' . self::DEFAULT_RANGE_DAYS . ' days', $to);
        if ($from >= $to) { throw HttpException::validation([['field' => 'to', 'message' => 'Must be after from.']]); }
        if (Clock::ts($to) - Clock::ts($from) > self::MAX_RANGE_DAYS * 86400) { throw HttpException::validation([['field' => 'from', 'message' => 'The range can be at most ' . self::MAX_RANGE_DAYS . ' days.']]); }
        return [$from, $to];
    }

    private static function time(string $iso, string $field): string
    {
        return Clock::parseIso($iso) ?? throw HttpException::validation([['field' => $field, 'message' => 'Use an ISO date-time like 2026-05-01T00:00:00Z.']]);
    }

    private static function scalar(mixed $v): int|float|bool|string|null
    {
        return is_string($v) ? mb_substr($v, 0, 200) : (is_int($v) || is_float($v) || is_bool($v) ? $v : null);
    }

    /** A scalar, a list of scalars or a flat object of scalars; anything deeper is dropped. */
    private static function value(mixed $v): mixed
    {
        if (!is_array($v)) { return self::scalar($v); }
        $out = [];
        foreach (array_slice($v, 0, 20, true) as $k => $x) {
            $s = self::scalar($x);
            if ($s !== null) { $out[is_string($k) ? mb_substr($k, 0, 50) : $k] = $s; }
        }
        if ($out === []) { return null; }
        return array_is_list($v) ? array_values($out) : $out;
    }

    /** @param list<string> $allowed @return array<string, mixed>|\stdClass */
    private static function meta(mixed $raw, array $allowed): array|\stdClass
    {
        $m = json_decode((string) $raw, true);
        $out = [];
        if (is_array($m)) {
            foreach ($allowed as $k) {
                if (!array_key_exists($k, $m)) { continue; }
                $v = self::value($m[$k]);
                if ($v !== null) { $out[$k] = $v; }
            }
        }
        return $out === [] ? new \stdClass() : $out;
    }

    public function audit(Request $r): Response
    {
        $q = Validator::query($r->query, self::PAGE + [
            'action' => ['type' => 'string', 'max' => 100, 'regex' => '/^[a-z_.]+$/'], 'actionPrefix' => ['type' => 'string', 'max' => 100, 'regex' => '/^[a-z_.]+$/'],
            'entityType' => ['type' => 'string', 'max' => 50, 'regex' => '/^[a-z_]+$/'], 'entityId' => ['type' => 'string', 'max' => 64, 'regex' => '/^[A-Za-z0-9_-]+$/'],
            'actorId' => ['type' => 'string', 'uuid' => true], 'from' => ['type' => 'string', 'max' => 40], 'to' => ['type' => 'string', 'max' => 40]]);
        [$page, $size] = self::paging($q);
        [$from, $to] = self::range($q);
        $w = ['a.created_at >= ?', 'a.created_at < ?']; $p = [$from, $to];
        if (isset($q['action'])) { $w[] = 'a.action = ?'; $p[] = $q['action']; }
        if (isset($q['actionPrefix'])) { $w[] = "a.action LIKE ? ESCAPE '|'"; $p[] = preg_replace('/[|%_]/', '|$0', $q['actionPrefix']) . '%'; }
        if (isset($q['entityType'])) { $w[] = 'a.entity_type = ?'; $p[] = $q['entityType']; }
        if (isset($q['entityId'])) { $w[] = 'a.entity_id = ?'; $p[] = $q['entityId']; }
        if (isset($q['actorId'])) { $w[] = 'a.actor_user_id = ?'; $p[] = $q['actorId']; }
        $where = implode(' AND ', $w);
        $rows = $this->db->all("SELECT a.id, a.action, a.entity_type, a.entity_id, a.metadata, a.created_at, a.actor_user_id, u.display_name AS actor_name
            FROM audit_log a LEFT JOIN users u ON u.id = a.actor_user_id WHERE $where ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?", [...$p, $size, ($page - 1) * $size]);
        return Response::json(['audit' => array_map(static fn(array $a): array => [
            'id' => $a['id'], 'action' => $a['action'], 'entityType' => $a['entity_type'], 'entityId' => $a['entity_id'],
            'actor' => $a['actor_user_id'] === null ? null : ['id' => $a['actor_user_id'], 'displayName' => $a['actor_name']],
            'metadata' => self::meta($a['metadata'], self::AUDIT_META), 'createdAt' => Clock::iso($a['created_at']),
        ], $rows), 'total' => (int) $this->db->value("SELECT COUNT(*) FROM audit_log a WHERE $where", $p), 'page' => $page, 'pageSize' => $size, 'from' => Clock::iso($from), 'to' => Clock::iso($to)]);
    }

    public function securityEvents(Request $r): Response
    {
        $q = Validator::query($r->query, self::PAGE + ['type' => ['type' => 'string', 'enum' => self::SECURITY_TYPES], 'userId' => ['type' => 'string', 'uuid' => true],
            'from' => ['type' => 'string', 'max' => 40], 'to' => ['type' => 'string', 'max' => 40]]);
        [$page, $size] = self::paging($q);
        [$from, $to] = self::range($q);
        $w = ['e.created_at >= ?', 'e.created_at < ?']; $p = [$from, $to];
        if (isset($q['type'])) { $w[] = 'e.event_type = ?'; $p[] = $q['type']; }
        if (isset($q['userId'])) { $w[] = 'e.user_id = ?'; $p[] = $q['userId']; }
        $where = implode(' AND ', $w);
        // Explicit column list: the device identifier hash is never selected.
        $rows = $this->db->all("SELECT e.id, e.event_type, e.metadata, e.created_at, e.user_id, u.display_name, e.device_id, d.device_type, d.browser_family, d.operating_system, d.status AS device_status
            FROM security_events e LEFT JOIN users u ON u.id = e.user_id LEFT JOIN devices d ON d.id = e.device_id WHERE $where ORDER BY e.created_at DESC, e.id DESC LIMIT ? OFFSET ?", [...$p, $size, ($page - 1) * $size]);
        return Response::json(['events' => array_map(static fn(array $e): array => [
            'id' => $e['id'], 'type' => $e['event_type'],
            'user' => $e['user_id'] === null ? null : ['id' => $e['user_id'], 'displayName' => $e['display_name']],
            'device' => $e['device_id'] === null ? null : ['id' => $e['device_id'], 'type' => $e['device_type'], 'browser' => $e['browser_family'], 'os' => $e['operating_system'], 'status' => $e['device_status']],
            'metadata' => self::meta($e['metadata'], self::SECURITY_META), 'createdAt' => Clock::iso($e['created_at']),
        ], $rows), 'total' => (int) $this->db->value("SELECT COUNT(*) FROM security_events e WHERE $where", $p), 'page' => $page, 'pageSize' => $size, 'from' => Clock::iso($from), 'to' => Clock::iso($to)]);
    }
}
