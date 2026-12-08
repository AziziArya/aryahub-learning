<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Analytics\EventRecorder;

/**
 * Student-facing academic content. A student sees an item only if it is published AND (platform-wide OR in one of their
 * groups). Platform-level item state (published/archived) is separate from the student's own completion state.
 */
final class AcademicService
{
    /** @var list<callable(string, string): void> run inside the state transaction when an assignment is marked completed (user id, assignment id) */
    private array $completionListeners = [];

    private ?FileService $files = null;

    public function __construct(private readonly Database $db, private readonly EventRecorder $events) {}

    public function useFiles(FileService $files): void { $this->files = $files; }

    /** @param callable(string, string): void $fn */
    public function onAssignmentCompleted(callable $fn): void { $this->completionListeners[] = $fn; }

    /** SQL fragment: $a is the table alias; needs one `?` bound to the user id. */
    public static function visible(string $a): string
    {
        return "$a.status = 'published' AND ($a.visibility = 'platform' OR $a.group_id IS NULL OR $a.group_id IN (SELECT gm.group_id FROM group_memberships gm WHERE gm.user_id = ? AND gm.status = 'active'))";
    }

    /** @return list<array<string, mixed>> */
    public function subjects(): array
    {
        $subjects = $this->db->all("SELECT id, name, description FROM subjects WHERE status = 'active' ORDER BY name");
        $topics = [];
        foreach ($this->db->all("SELECT id, subject_id, name FROM topics WHERE status = 'active' ORDER BY name") as $t) { $topics[$t['subject_id']][] = ['id' => $t['id'], 'name' => $t['name']]; }
        return array_map(static fn(array $s): array => $s + ['topics' => $topics[$s['id']] ?? []], $subjects);
    }

    /** Derived, student-specific state (never stored as one ambiguous field). @param array<string, mixed> $r */
    private static function assignmentState(array $r): string
    {
        $now = Clock::now()->getTimestamp();
        if (($r['my_status'] ?? 'not_started') === 'completed') { return 'completed'; }
        if ($r['due_at'] !== null && Clock::ts($r['due_at']) < $now) { return 'overdue'; }
        if ($r['assigned_at'] !== null && Clock::ts($r['assigned_at']) > $now) { return 'upcoming'; }
        return ($r['my_status'] ?? '') === 'in_progress' ? 'in_progress' : 'available';
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function assignmentRow(array $r): array
    {
        return ['id' => $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'subjectId' => $r['subject_id'], 'topicId' => $r['topic_id'],
            'assignedAt' => Clock::iso($r['assigned_at']), 'dueAt' => Clock::iso($r['due_at']), 'myStatus' => $r['my_status'] ?? 'not_started', 'completedAt' => Clock::iso($r['completed_at'] ?? null), 'state' => self::assignmentState($r)];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function assignments(Principal $u, string $filter, int $page, int $size): array
    {
        $where = self::visible('t') . ($filter === 'open' ? " AND COALESCE(s.status, 'not_started') <> 'completed'" : ($filter === 'completed' ? " AND s.status = 'completed'" : ''));
        $base = "FROM assignments t LEFT JOIN assignment_user_states s ON s.assignment_id = t.id AND s.user_id = ? WHERE $where";
        $total = (int) $this->db->value("SELECT COUNT(*) $base", [$u->userId, $u->userId]);
        $rows = $this->db->all("SELECT t.id, t.title, t.description, t.subject_id, t.topic_id, t.assigned_at, t.due_at, s.status AS my_status, s.completed_at $base ORDER BY (t.due_at IS NULL), t.due_at ASC, t.id LIMIT ? OFFSET ?", [$u->userId, $u->userId, $size, ($page - 1) * $size]);
        return ['items' => array_map(self::assignmentRow(...), $rows), 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function assignment(Principal $u, string $id): array
    {
        $r = $this->db->one('SELECT t.id, t.title, t.description, t.subject_id, t.topic_id, t.assigned_at, t.due_at, s.status AS my_status, s.completed_at FROM assignments t LEFT JOIN assignment_user_states s ON s.assignment_id = t.id AND s.user_id = ? WHERE t.id = ? AND ' . self::visible('t'), [$u->userId, $id, $u->userId])
            ?? throw HttpException::notFound('Assignment not found.');
        $this->events->record($u->userId, 'assignment_viewed', $u->sessionId, 'assignment', $id);
        return self::assignmentRow($r) + [
            'files' => $this->files?->of('assignment', $id) ?? [],
            'resources' => $this->resourcesVia('resource_assignments', 'assignment_id', $id, $u),
            'quizzes' => $this->quizzesVia('assignment_quizzes', 'assignment_id', $id),
            'exams' => array_map(self::examRow(...), $this->db->all('SELECT e.* FROM exams e JOIN exam_assignments ea ON ea.exam_id = e.id WHERE ea.assignment_id = ? AND ' . self::visible('e') . ' ORDER BY e.exam_at', [$id, $u->userId])),
        ];
    }

    /** Self-reported progress: the platform cannot verify real-world completion, so it never claims to (spec s.79). @return array<string, mixed> */
    public function setAssignmentState(Principal $u, string $id, string $status): array
    {
        $this->db->one('SELECT 1 FROM assignments t WHERE t.id = ? AND ' . self::visible('t'), [$id, $u->userId]) ?? throw HttpException::notFound('Assignment not found.');
        $now = Clock::db();
        $this->db->transaction(function () use ($u, $id, $status, $now): void {
            $this->db->exec(
                'INSERT INTO assignment_user_states (id, user_id, assignment_id, status, started_at, completed_at, updated_at) VALUES (?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), started_at = COALESCE(started_at, VALUES(started_at)), completed_at = VALUES(completed_at), updated_at = VALUES(updated_at)',
                [Ids::uuidv7(), $u->userId, $id, $status, $status === 'not_started' ? null : $now, $status === 'completed' ? $now : null, $now]);
            if ($status !== 'not_started') { $this->events->record($u->userId, 'assignment_started', $u->sessionId, 'assignment', $id, [], "assignment_started:{$u->userId}:$id"); }
            if ($status === 'completed') {
                $this->events->record($u->userId, 'assignment_completed', $u->sessionId, 'assignment', $id, [], "assignment_completed:{$u->userId}:$id");
                foreach ($this->completionListeners as $fn) { $fn($u->userId, $id); }
            }
        });
        return $this->assignment($u, $id);
    }

    /** @param array<string, mixed> $e @return array<string, mixed> */
    private static function examRow(array $e): array
    {
        $secs = Clock::ts($e['exam_at']) - Clock::now()->getTimestamp();
        return ['id' => $e['id'], 'title' => $e['title'], 'description' => $e['description'], 'subjectId' => $e['subject_id'], 'topicId' => $e['topic_id'], 'examAt' => Clock::iso($e['exam_at']),
            'durationMinutes' => $e['duration_minutes'] === null ? null : (int) $e['duration_minutes'], 'daysRemaining' => $secs < 0 ? null : (int) floor($secs / 86400), 'past' => $secs < 0];
    }

    /** @return list<array<string, mixed>> */
    public function exams(Principal $u, string $when): array
    {
        $cond = $when === 'past' ? 'e.exam_at < ?' : ($when === 'all' ? '? IS NOT NULL' : 'e.exam_at >= ?');
        $order = $when === 'past' ? 'e.exam_at DESC' : 'e.exam_at ASC';
        return array_map(self::examRow(...), $this->db->all("SELECT e.* FROM exams e WHERE " . self::visible('e') . " AND $cond ORDER BY $order LIMIT 200", [$u->userId, Clock::db()]));
    }

    /** @return array<string, mixed> */
    public function exam(Principal $u, string $id): array
    {
        $e = $this->db->one('SELECT e.* FROM exams e WHERE e.id = ? AND ' . self::visible('e'), [$id, $u->userId]) ?? throw HttpException::notFound('Exam not found.');
        $this->events->record($u->userId, 'exam_viewed', $u->sessionId, 'exam', $id);
        return self::examRow($e) + [
            'resources' => $this->resourcesVia('resource_exams', 'exam_id', $id, $u),
            'quizzes' => $this->quizzesVia('exam_quizzes', 'exam_id', $id),
            'assignments' => array_map(self::assignmentRow(...), $this->db->all('SELECT t.id, t.title, t.description, t.subject_id, t.topic_id, t.assigned_at, t.due_at, s.status AS my_status, s.completed_at FROM assignments t JOIN exam_assignments ea ON ea.assignment_id = t.id LEFT JOIN assignment_user_states s ON s.assignment_id = t.id AND s.user_id = ? WHERE ea.exam_id = ? AND ' . self::visible('t') . ' ORDER BY t.due_at', [$u->userId, $id, $u->userId])),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function resources(Principal $u, ?string $subjectId, ?string $type, ?string $q): array
    {
        $like = $q === null || $q === '' ? null : '%' . preg_replace('/[|%_]/', '|$0', $q) . '%';
        $rows = $this->db->all(
            "SELECT r.* FROM resources r WHERE " . self::visible('r') . " AND (? IS NULL OR r.subject_id = ?) AND (? IS NULL OR r.resource_type = ?) AND (? IS NULL OR r.title LIKE ? ESCAPE '|') ORDER BY r.created_at DESC LIMIT 200",
            [$u->userId, $subjectId, $subjectId, $type, $type, $like, $like]);
        return array_map(self::resourceRow(...), $rows);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function resourceRow(array $r): array
    {
        return ['id' => $r['id'], 'title' => $r['title'], 'description' => $r['description'], 'type' => $r['resource_type'], 'subjectId' => $r['subject_id'], 'topicId' => $r['topic_id'], 'externalUrl' => $r['external_url']];
    }

    /** @return array<string, mixed> */
    public function resource(Principal $u, string $id): array
    {
        $r = $this->db->one('SELECT r.* FROM resources r WHERE r.id = ? AND ' . self::visible('r'), [$id, $u->userId]) ?? throw HttpException::notFound('Resource not found.');
        $this->events->record($u->userId, 'resource_viewed', $u->sessionId, 'resource', $id, ['type' => $r['resource_type']]);
        return self::resourceRow($r) + [
            'files' => $this->files?->of('resource', $id) ?? [],
            'quizzes' => $this->quizzesVia('resource_quizzes', 'resource_id', $id),
            'assignments' => array_map(static fn(array $a): array => ['id' => $a['id'], 'title' => $a['title']], $this->db->all('SELECT t.id, t.title FROM assignments t JOIN resource_assignments ra ON ra.assignment_id = t.id WHERE ra.resource_id = ? AND ' . self::visible('t'), [$id, $u->userId])),
            'exams' => array_map(self::examRow(...), $this->db->all('SELECT e.* FROM exams e JOIN resource_exams re ON re.exam_id = e.id WHERE re.resource_id = ? AND ' . self::visible('e') . ' ORDER BY e.exam_at', [$id, $u->userId])),
        ];
    }

    /** What matters today: urgent academic items, then continue-where-I-left-off, then recent results. @return array<string, mixed> */
    public function dashboard(Principal $u): array
    {
        $open = $this->assignments($u, 'open', 1, 5);
        $total = (int) $this->db->value('SELECT COUNT(*) FROM assignments t WHERE ' . self::visible('t'), [$u->userId]);
        $done = (int) $this->db->value("SELECT COUNT(*) FROM assignment_user_states s JOIN assignments t ON t.id = s.assignment_id WHERE s.user_id = ? AND s.status = 'completed' AND " . self::visible('t'), [$u->userId, $u->userId]);
        $attempts = $this->db->all("SELECT a.id, a.started_at, z.id AS quiz_id, z.title FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id WHERE a.user_id = ? AND a.status = 'in_progress' ORDER BY a.started_at DESC LIMIT 5", [$u->userId]);
        $recent = $this->db->all("SELECT a.id, a.submitted_at, a.percentage, z.id AS quiz_id, z.title FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id WHERE a.user_id = ? AND a.status = 'submitted' ORDER BY a.submitted_at DESC LIMIT 5", [$u->userId]);
        return [
            'assignments' => ['open' => $open['items'], 'completed' => $done, 'total' => $total],
            'exams' => array_slice($this->exams($u, 'upcoming'), 0, 3),
            'openAttempts' => array_map(static fn(array $a): array => ['attemptId' => $a['id'], 'quizId' => $a['quiz_id'], 'title' => $a['title'], 'startedAt' => Clock::iso($a['started_at'])], $attempts),
            'recentResults' => array_map(static fn(array $a): array => ['attemptId' => $a['id'], 'quizId' => $a['quiz_id'], 'title' => $a['title'], 'percentage' => (float) $a['percentage'], 'submittedAt' => Clock::iso($a['submitted_at'])], $recent),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function resourcesVia(string $link, string $col, string $id, Principal $u): array
    {
        return array_map(self::resourceRow(...), $this->db->all("SELECT r.* FROM resources r JOIN $link l ON l.resource_id = r.id WHERE l.$col = ? AND " . self::visible('r') . ' ORDER BY r.title', [$id, $u->userId]));
    }

    /** @return list<array<string, mixed>> only quizzes a student could actually start */
    private function quizzesVia(string $link, string $col, string $id): array
    {
        $rows = $this->db->all("SELECT z.id, z.title, z.difficulty, z.quiz_type FROM quizzes z JOIN $link l ON l.quiz_id = z.id WHERE l.$col = ? AND z.status = 'published' AND z.current_version_id IS NOT NULL AND (z.quiz_type = 'official' OR z.visibility = 'public') ORDER BY z.title", [$id]);
        return array_map(static fn(array $z): array => ['id' => $z['id'], 'title' => $z['title'], 'difficulty' => $z['difficulty'], 'type' => $z['quiz_type']], $rows);
    }
}
