<?php
declare(strict_types=1);

namespace AryaHub\Modules\Study;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;

/**
 * Saved sound mixes and the study garden (migration 019). The garden stores only which plant a room session was given:
 * grown, growing or withered follows from the server-measured focus session, so a browser cannot claim a plant.
 */
final class StudyWorld
{
    public const MIGRATION = '019_study_world.sql';
    public const CHANNELS = ['rain', 'thunder', 'fire', 'wind', 'cafe', 'brown', 'white'];
    public const SPECIES = ['crocus', 'tulip', 'cypress', 'pomegranate'];
    public const MIX_LIMIT = 12;
    /** Stopping before this leaves no trace in the garden: it was a false start, not an abandoned session. */
    public const GRACE_SECONDS = 120;
    private const STATE = "CASE WHEN f.status = 'completed' THEN 'grown' WHEN f.status IN ('active','paused') THEN 'growing' WHEN f.focus_seconds >= " . self::GRACE_SECONDS . " THEN 'withered' END";
    private const FROM = 'FROM study_plants p JOIN focus_sessions f ON f.id = p.focus_session_id WHERE p.user_id = ?';

    private ?bool $available = null;

    public function __construct(private readonly Database $db) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    private function need(): void
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'This needs database migration ' . self::MIGRATION . '.'); }
    }

    public function plant(string $uid, string $sessionId, string $species): void
    {
        if (!$this->available()) { return; }
        $this->db->exec('INSERT INTO study_plants (focus_session_id, user_id, species, created_at) VALUES (?,?,?,?)', [$sessionId, $uid, $species, Clock::db()]);
    }

    /** @return array{species: string, state: string}|null the plant of one session */
    public function plantOf(string $uid, string $sessionId): ?array
    {
        if (!$this->available()) { return null; }
        $r = $this->db->one('SELECT p.species, ' . self::STATE . ' AS state ' . self::FROM . ' AND p.focus_session_id = ?', [$uid, $sessionId]);
        return $r === null || $r['state'] === null ? null : ['species' => $r['species'], 'state' => $r['state']];
    }

    /** @return array<string, mixed> the newest 60 plants and the totals */
    public function garden(string $uid): array
    {
        if (!$this->available()) { return ['available' => false, 'plants' => [], 'grown' => 0, 'withered' => 0]; }
        $rows = $this->db->all('SELECT p.species, ' . self::STATE . ' AS state, f.focus_seconds, f.started_at ' . self::FROM . ' HAVING state IS NOT NULL ORDER BY f.started_at DESC, p.focus_session_id DESC LIMIT 60', [$uid]);
        $totals = array_column($this->db->all('SELECT ' . self::STATE . ' AS state, COUNT(*) AS n ' . self::FROM . ' GROUP BY state', [$uid]), 'n', 'state');
        return ['available' => true,
            'plants' => array_map(static fn(array $r): array => ['species' => $r['species'], 'state' => $r['state'], 'minutes' => intdiv((int) $r['focus_seconds'], 60), 'startedAt' => Clock::iso($r['started_at'])], $rows),
            'grown' => (int) ($totals['grown'] ?? 0), 'withered' => (int) ($totals['withered'] ?? 0)];
    }

    /** @return array<string, mixed> */
    public function mixes(string $uid): array
    {
        if (!$this->available()) { return ['available' => false, 'mixes' => []]; }
        $rows = $this->db->all('SELECT id, name, levels FROM study_mixes WHERE user_id = ? ORDER BY name, id', [$uid]);
        return ['available' => true, 'mixes' => array_map(static fn(array $r): array => ['id' => $r['id'], 'name' => $r['name'], 'levels' => (object) (json_decode($r['levels'], true) ?: [])], $rows)];
    }

    /** Saves under a name; the same name replaces. @return array<string, mixed> */
    public function saveMix(string $uid, string $name, mixed $levels): array
    {
        $this->need();
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $clean = [];
        $bad = !is_array($levels) || $levels === [] || array_is_list($levels);
        foreach ($bad ? [] : $levels as $channel => $level) {
            if (!in_array($channel, self::CHANNELS, true) || !is_int($level) || $level < 0 || $level > 100) { $bad = true; break; }
            if ($level > 0) { $clean[$channel] = $level; }
        }
        if ($name === '') { throw HttpException::validation([['field' => 'name', 'message' => 'Required.']]); }
        if ($bad || $clean === []) { throw HttpException::validation([['field' => 'levels', 'message' => 'Give at least one known sound a level from 1 to 100.']]); }
        $this->db->transaction(function () use ($uid, $name, $clean): void {
            $this->db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$uid]);   // two saves at once must not pass the limit together
            if ($this->db->one('SELECT 1 FROM study_mixes WHERE user_id = ? AND name = ?', [$uid, $name]) === null
                && (int) $this->db->value('SELECT COUNT(*) FROM study_mixes WHERE user_id = ?', [$uid]) >= self::MIX_LIMIT) {
                throw HttpException::conflict('MIX_LIMIT', 'Delete a saved mix first.');
            }
            $this->db->exec('INSERT INTO study_mixes (id, user_id, name, levels, updated_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE levels = VALUES(levels), updated_at = VALUES(updated_at)',
                [Ids::uuidv7(), $uid, $name, json_encode($clean, JSON_THROW_ON_ERROR), Clock::db()]);
        });
        return $this->mixes($uid);
    }

    /** @return array<string, mixed> */
    public function deleteMix(string $uid, string $id): array
    {
        $this->need();
        if ($this->db->exec('DELETE FROM study_mixes WHERE id = ? AND user_id = ?', [$id, $uid]) === 0) { throw HttpException::notFound('Mix not found.'); }
        return $this->mixes($uid);
    }
}
