<?php
declare(strict_types=1);

namespace AryaHub\Modules\Community;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Audit\AuditLog;
use AryaHub\Modules\Auth\PersonName;

/**
 * Study groups joined with a code, and the admin's weekly challenge (tables from migration 016).
 * Group quizzes are quizzes every student may already open (official or approved public), so a group never shows unreviewed
 * content. Only members see a group; anyone else gets "not found". Rankings show short names and leave out students who hid
 * themselves from the leaderboard.
 */
final class GroupService
{
    public const MIGRATION = '016_study_groups.sql';
    public const MAX_MEMBERS = 30;
    public const MAX_OWNED = 5;
    public const MAX_JOINED = 20;
    public const MAX_QUIZZES = 30;
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const OPEN = "z.status = 'published' AND z.current_version_id IS NOT NULL AND (z.quiz_type = 'official' OR z.visibility = 'public')";

    /** Member counters (and the size limit) hold students; an administrator who is a member is listed but not counted. */
    private const STUDENT = "IN (SELECT id FROM users WHERE role = 'student')";

    private ?bool $available = null;

    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    private function requireTables(): void
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'Run the database migration first.'); }
    }

    /** @return array<string, mixed> */
    private function member(string $uid, string $groupId): array
    {
        $this->requireTables();
        return $this->db->one("SELECT g.* FROM study_groups g JOIN study_group_members m ON m.group_id = g.id AND m.user_id = ? AND m.status = 'active' WHERE g.id = ?", [$uid, $groupId])
            ?? throw HttpException::notFound('Group not found.');
    }

    /** @return array<string, mixed> */
    private function owned(string $uid, string $groupId): array
    {
        $g = $this->member($uid, $groupId);
        if ($g['owner_id'] !== $uid) { throw HttpException::forbidden('Only the group creator can do this.'); }
        return $g;
    }

    /** @return array<string, mixed> */
    public function mine(string $uid): array
    {
        if (!$this->available()) { return ['available' => false, 'groups' => []]; }
        $rows = $this->db->all("SELECT g.id, g.name, g.owner_id, (SELECT COUNT(*) FROM study_group_members x WHERE x.group_id = g.id AND x.status = 'active' AND x.user_id " . self::STUDENT . ") AS n
            FROM study_groups g JOIN study_group_members m ON m.group_id = g.id AND m.user_id = ? AND m.status = 'active' ORDER BY g.created_at, g.id", [$uid]);
        return ['available' => true, 'groups' => array_map(static fn(array $g): array => ['id' => $g['id'], 'name' => $g['name'], 'members' => (int) $g['n'], 'isOwner' => $g['owner_id'] === $uid], $rows)];
    }

    private function joinedCount(string $uid): int
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM study_group_members WHERE user_id = ? AND status = 'active'", [$uid]);
    }

    /** @return array{id: string, code: string} */
    public function create(string $uid, string $name): array
    {
        $this->requireTables();
        if ((int) $this->db->value('SELECT COUNT(*) FROM study_groups WHERE owner_id = ?', [$uid]) >= self::MAX_OWNED || $this->joinedCount($uid) >= self::MAX_JOINED) {
            throw HttpException::conflict('TOO_MANY_GROUPS', 'You are in as many groups as allowed.');
        }
        $code = '';
        for ($i = 0; $i < 8; $i++) { $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)]; }
        $id = Ids::uuidv7();
        $this->db->transaction(function () use ($id, $uid, $name, $code): void {
            $this->db->exec('INSERT INTO study_groups (id, name, code, owner_id, created_at) VALUES (?,?,?,?,?)', [$id, $name, $code, $uid, Clock::db()]);
            $this->db->exec('INSERT INTO study_group_members (group_id, user_id, joined_at) VALUES (?,?,?)', [$id, $uid, Clock::db()]);
        });
        return ['id' => $id, 'code' => $code];
    }

    /** @return array{id: string} */
    public function join(string $uid, string $code): array
    {
        $this->requireTables();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        return $this->db->transaction(function () use ($uid, $code): array {
            $unknown = HttpException::notFound('No group has this code.');
            $g = $this->db->one('SELECT id FROM study_groups WHERE code = ? FOR UPDATE', [$code]) ?? throw $unknown;
            $state = $this->db->value('SELECT status FROM study_group_members WHERE group_id = ? AND user_id = ?', [$g['id'], $uid]);
            if ($state === 'removed') { throw $unknown; }   // someone the creator removed does not come back with the same code
            if ($state === 'active') { return ['id' => $g['id']]; }
            if ($this->joinedCount($uid) >= self::MAX_JOINED) { throw HttpException::conflict('TOO_MANY_GROUPS', 'You are in as many groups as allowed.'); }
            if ((int) $this->db->value("SELECT COUNT(*) FROM study_group_members WHERE group_id = ? AND status = 'active' AND user_id " . self::STUDENT, [$g['id']]) >= self::MAX_MEMBERS) {
                throw HttpException::conflict('GROUP_FULL', 'This group is full.');
            }
            $this->db->exec('INSERT INTO study_group_members (group_id, user_id, joined_at) VALUES (?,?,?)', [$g['id'], $uid, Clock::db()]);
            return ['id' => $g['id']];
        });
    }

    /** @return array<string, mixed> */
    public function detail(Principal $u, string $groupId): array
    {
        $g = $this->member($u->userId, $groupId);
        $isOwner = $g['owner_id'] === $u->userId;
        $members = $this->db->all("SELECT u.id, u.display_name, u.role, p.show_on_leaderboard AS visible, (SELECT COALESCE(SUM(x.amount), 0) FROM xp_events x WHERE x.user_id = u.id AND x.created_at >= ?) AS xp
            FROM study_group_members m JOIN users u ON u.id = m.user_id AND u.account_status = 'active' JOIN user_preferences p ON p.user_id = u.id
            WHERE m.group_id = ? AND m.status = 'active' ORDER BY (u.role <> 'student'), xp DESC, m.joined_at, u.id", [Clock::plus('-7 days'), $groupId]);
        $name = static fn(array $r): string => (string) PersonName::forViewer($r['display_name'], $r['id'] === $u->userId);
        $quizzes = $this->db->all('SELECT z.id, z.title FROM study_group_quizzes q JOIN quizzes z ON z.id = q.quiz_id WHERE q.group_id = ? AND ' . self::OPEN . ' ORDER BY q.added_at, z.id', [$groupId]);
        foreach ($quizzes as &$z) {
            $scores = $this->db->all("SELECT u.id, u.display_name, MAX(a.percentage) AS best FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id AND v.quiz_id = ?
                JOIN study_group_members m ON m.user_id = a.user_id AND m.group_id = ? AND m.status = 'active' JOIN users u ON u.id = a.user_id AND u.account_status = 'active' AND u.role = 'student'
                JOIN user_preferences p ON p.user_id = u.id WHERE a.status = 'submitted' AND (p.show_on_leaderboard = 1 OR u.id = ?) GROUP BY u.id, u.display_name ORDER BY best DESC, u.id", [$z['id'], $groupId, $u->userId]);
            $z['results'] = array_map(static fn(array $r): array => ['name' => $name($r), 'percentage' => (float) $r['best'], 'isMe' => $r['id'] === $u->userId], $scores);
        }
        unset($z);
        return [
            'id' => $g['id'], 'name' => $g['name'], 'code' => $g['code'], 'isOwner' => $isOwner, 'maxMembers' => self::MAX_MEMBERS, 'memberCount' => count(array_filter($members, static fn(array $r): bool => $r['role'] === 'student')),
            // The creator needs every member to be able to remove one; others see only those who show themselves.
            // An administrator who is a member stays listed, last and without points: points here are a ranking of students.
            'members' => array_values(array_map(static fn(array $r): array => ['name' => $name($r), 'xp' => $r['role'] === 'student' && ((int) $r['visible'] === 1 || $r['id'] === $u->userId) ? (int) $r['xp'] : null, 'isMe' => $r['id'] === $u->userId, 'isOwner' => $r['id'] === $g['owner_id']]
                + ($r['role'] === 'admin' ? ['isAdmin' => true] : [])   // only on the administrator's row, for the tag beside the name
                + ($isOwner ? ['userId' => $r['id']] : []), array_filter($members, static fn(array $r): bool => $isOwner || (int) $r['visible'] === 1 || $r['id'] === $u->userId))),
            'quizzes' => $quizzes,
        ];
    }

    public function leave(string $uid, string $groupId): void
    {
        $g = $this->member($uid, $groupId);
        if ($g['owner_id'] === $uid) { throw HttpException::conflict('OWNER_CANNOT_LEAVE', 'The creator deletes the group instead.'); }
        $this->db->exec('DELETE FROM study_group_members WHERE group_id = ? AND user_id = ?', [$groupId, $uid]);
    }

    public function removeMember(string $uid, string $groupId, string $memberId): void
    {
        $this->owned($uid, $groupId);
        if ($memberId === $uid || $this->db->exec("UPDATE study_group_members SET status = 'removed' WHERE group_id = ? AND user_id = ? AND status = 'active'", [$groupId, $memberId]) === 0) {
            throw HttpException::notFound('Member not found.');
        }
    }

    public function delete(string $uid, string $groupId): void
    {
        $this->owned($uid, $groupId);
        $this->db->exec('DELETE FROM study_groups WHERE id = ?', [$groupId]);
    }

    public function addQuiz(string $uid, string $groupId, string $quizId): void
    {
        $this->member($uid, $groupId);
        $this->db->value('SELECT 1 FROM quizzes z WHERE z.id = ? AND ' . self::OPEN, [$quizId]) ?? throw HttpException::notFound('Quiz not found.');
        if ((int) $this->db->value('SELECT COUNT(*) FROM study_group_quizzes WHERE group_id = ?', [$groupId]) >= self::MAX_QUIZZES) { throw HttpException::conflict('TOO_MANY_QUIZZES', 'Remove a quiz first.'); }
        $this->db->exec('INSERT IGNORE INTO study_group_quizzes (group_id, quiz_id, added_by, added_at) VALUES (?,?,?,?)', [$groupId, $quizId, $uid, Clock::db()]);
    }

    public function removeQuiz(string $uid, string $groupId, string $quizId): void
    {
        $g = $this->member($uid, $groupId);
        $row = $this->db->one('SELECT added_by FROM study_group_quizzes WHERE group_id = ? AND quiz_id = ?', [$groupId, $quizId]) ?? throw HttpException::notFound('Quiz not found.');
        if ($g['owner_id'] !== $uid && $row['added_by'] !== $uid) { throw HttpException::forbidden('Only the creator or whoever added it can remove it.'); }
        $this->db->exec('DELETE FROM study_group_quizzes WHERE group_id = ? AND quiz_id = ?', [$groupId, $quizId]);
    }

    /** @return array<string, mixed> */
    public function adminList(): array
    {
        if (!$this->available()) { return ['available' => false, 'groups' => []]; }
        $rows = $this->db->all("SELECT g.id, g.name, g.created_at, u.display_name AS owner, (SELECT COUNT(*) FROM study_group_members m WHERE m.group_id = g.id AND m.status = 'active' AND m.user_id " . self::STUDENT . ") AS n
            FROM study_groups g JOIN users u ON u.id = g.owner_id ORDER BY g.created_at DESC, g.id LIMIT 200");
        return ['available' => true, 'groups' => array_map(static fn(array $g): array => ['id' => $g['id'], 'name' => $g['name'], 'owner' => $g['owner'], 'members' => (int) $g['n'], 'createdAt' => Clock::iso($g['created_at'])], $rows)];
    }

    public function adminDelete(Principal $admin, string $groupId): void
    {
        $this->requireTables();
        if ($this->db->exec('DELETE FROM study_groups WHERE id = ?', [$groupId]) === 0) { throw HttpException::notFound('Group not found.'); }
        $this->audit->audit($admin->userId, 'group.deleted', 'study_group', $groupId);
    }

    // ---- weekly challenge ----

    /** The running challenge (or the last one that ended), with the first submitted attempt of each student inside its window. @return array<string, mixed> */
    public function weekly(Principal $u): array
    {
        if (!$this->available()) { return ['challenge' => null]; }
        $now = Clock::db();
        $c = $this->db->one('SELECT w.id, w.quiz_id, w.start_at, w.end_at, z.title FROM weekly_challenges w JOIN quizzes z ON z.id = w.quiz_id WHERE w.start_at <= ? AND ' . self::OPEN . ' ORDER BY (w.end_at < ?), w.start_at DESC, w.id DESC LIMIT 1', [$now, $now]);
        if ($c === null) { return ['challenge' => null]; }
        $rows = $this->db->all("SELECT a.user_id, a.percentage, a.submitted_at, u.display_name, p.show_on_leaderboard AS visible FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id AND v.quiz_id = ?
            JOIN users u ON u.id = a.user_id AND u.account_status = 'active' AND u.role = 'student' JOIN user_preferences p ON p.user_id = u.id
            WHERE a.status = 'submitted' AND a.submitted_at >= ? AND a.submitted_at <= ? ORDER BY a.submitted_at, a.id", [$c['quiz_id'], $c['start_at'], $c['end_at']]);
        $first = [];
        foreach ($rows as $r) { $first[$r['user_id']] ??= $r; }
        $mine = $first[$u->userId] ?? null;
        $shown = array_values(array_filter($first, static fn(array $r): bool => (int) $r['visible'] === 1));
        usort($shown, static fn(array $a, array $b): int => [(float) $b['percentage'], $a['submitted_at']] <=> [(float) $a['percentage'], $b['submitted_at']]);
        return ['challenge' => [
            'id' => $c['id'], 'quizId' => $c['quiz_id'], 'title' => $c['title'], 'startAt' => Clock::iso($c['start_at']), 'endAt' => Clock::iso($c['end_at']), 'ended' => $c['end_at'] < $now,
            'participants' => count($first), 'mine' => $mine === null ? null : ['percentage' => (float) $mine['percentage']],
            'top' => array_map(static fn(array $r): array => ['name' => (string) PersonName::forViewer($r['display_name'], $r['user_id'] === $u->userId), 'percentage' => (float) $r['percentage'], 'isMe' => $r['user_id'] === $u->userId], array_slice($shown, 0, 10)),
        ]];
    }

    /** @return array<string, mixed> */
    public function weeklyList(): array
    {
        if (!$this->available()) { return ['available' => false, 'challenges' => []]; }
        return ['available' => true, 'challenges' => array_map(static fn(array $c): array => ['id' => $c['id'], 'quizTitle' => $c['title'], 'startAt' => Clock::iso($c['start_at']), 'endAt' => Clock::iso($c['end_at'])],
            $this->db->all('SELECT w.id, w.start_at, w.end_at, z.title FROM weekly_challenges w JOIN quizzes z ON z.id = w.quiz_id ORDER BY w.start_at DESC, w.id DESC LIMIT 50'))];
    }

    /** @return array{id: string} */
    public function weeklyCreate(Principal $admin, string $quizId, string $startIso, string $endIso): array
    {
        $this->requireTables();
        $start = Clock::parseIso($startIso); $end = Clock::parseIso($endIso);
        if ($start === null || $end === null || $end <= $start || $end > Clock::plus('+62 days', $start)) { throw HttpException::validation([['field' => 'endAt', 'message' => 'Give a start and a later end, at most two months apart.']]); }
        $this->db->value('SELECT 1 FROM quizzes z WHERE z.id = ? AND ' . self::OPEN, [$quizId]) ?? throw HttpException::validation([['field' => 'quizId', 'message' => 'Choose a published quiz.']]);
        $id = Ids::uuidv7();
        $this->db->exec('INSERT INTO weekly_challenges (id, quiz_id, start_at, end_at, created_by, created_at) VALUES (?,?,?,?,?,?)', [$id, $quizId, $start, $end, $admin->userId, Clock::db()]);
        $this->audit->audit($admin->userId, 'weekly_challenge.created', 'weekly_challenge', $id);
        return ['id' => $id];
    }

    public function weeklyDelete(Principal $admin, string $id): void
    {
        $this->requireTables();
        if ($this->db->exec('DELETE FROM weekly_challenges WHERE id = ?', [$id]) === 0) { throw HttpException::notFound('Challenge not found.'); }
        $this->audit->audit($admin->userId, 'weekly_challenge.deleted', 'weekly_challenge', $id);
    }
}
