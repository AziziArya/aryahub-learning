<?php
declare(strict_types=1);

namespace AryaHub\Modules\Review;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Academic\AcademicService;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Quiz\QuizService;

/**
 * Mistake notebook, flashcards and spaced repetition (tables from migration 014; everything is switched off until then,
 * except flashcards of a quiz, which then simply remember nothing).
 *
 * Rules. A question answered wrong or left blank in a submitted attempt enters the notebook, due in 1 day. Intervals by box:
 * 1, 3, 7, 14, 30 days. "Known" (in a quiz or on a flashcard) moves one box up; known again in the last box means mastered and
 * the item leaves. "Not known" goes back to the first box. Answers are shown only for quizzes that reveal them after
 * submitting, and only to someone who already submitted that quiz or wrote it.
 */
final class ReviewService
{
    public const MIGRATION = '014_review.sql';
    public const INTERVALS = [1, 3, 7, 14, 30];
    public const DEFAULT_CAP = 20;
    public const MISSION_CARDS = 5;
    private const ZONE = 'Asia/Tehran';
    /** The quiz is still one this person may open (bind the user id once). */
    private const VISIBLE = "z.status = 'published' AND (z.quiz_type = 'official' OR z.visibility = 'public' OR z.created_by = ?)";

    private ?bool $available = null;

    public function __construct(private readonly Database $db, private readonly QuizService $quizzes, private readonly EventRecorder $events, private readonly AcademicService $academic) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    private function requireTables(): void
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'Run the database migration first.'); }
    }

    /** @return array{enabled: bool, dailyCap: int} */
    public function prefs(string $uid): array
    {
        $r = $this->available() ? $this->db->one('SELECT enabled, daily_cap FROM review_prefs WHERE user_id = ?', [$uid]) : null;
        return ['enabled' => $r === null ? true : (bool) $r['enabled'], 'dailyCap' => $r === null ? self::DEFAULT_CAP : (int) $r['daily_cap']];
    }

    public function setPrefs(string $uid, bool $enabled, int $cap): void
    {
        $this->requireTables();
        $this->db->exec('INSERT INTO review_prefs (user_id, enabled, daily_cap, updated_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), daily_cap = VALUES(daily_cap), updated_at = VALUES(updated_at)',
            [$uid, $enabled ? 1 : 0, $cap, Clock::db()]);
    }

    /** Runs inside the submit transaction. @param array<string, mixed> $attempt @param array<string, mixed> $result */
    public function onQuizSubmitted(array $attempt, array $result, string $quizId): void
    {
        $uid = (string) $attempt['user_id'];
        if (!$this->available() || !$this->prefs($uid)['enabled']) { return; }
        if (!$this->quizzes->settings((string) $attempt['quiz_version_id'])['show_answers_after_submit']) { return; }
        foreach ($result['perQuestion'] as $qid => $p) {
            $item = $this->db->one('SELECT box, lapses FROM review_items WHERE user_id = ? AND question_id = ?', [$uid, $qid]);
            if ($p['status'] === 'correct') {
                if ($item !== null) { $this->advance($uid, (string) $qid, (int) $item['box']); }
            } elseif ($item === null) {
                $this->insert($uid, (string) $qid, 'quiz');
            } else {
                $this->lapse($uid, (string) $qid);
            }
        }
    }

    private function due(int $box): string { return Clock::plus('+' . self::INTERVALS[$box] . ' days'); }

    private function insert(string $uid, string $qid, string $source): void
    {
        $this->db->exec('INSERT INTO review_items (user_id, question_id, source, box, due_at, created_at) VALUES (?,?,?,0,?,?)', [$uid, $qid, $source, $this->due(0), Clock::db()]);
    }

    private function advance(string $uid, string $qid, int $box): void
    {
        if ($box + 1 >= count(self::INTERVALS)) { $this->db->exec('DELETE FROM review_items WHERE user_id = ? AND question_id = ?', [$uid, $qid]); return; }
        $this->db->exec('UPDATE review_items SET box = ?, due_at = ?, last_reviewed_at = ? WHERE user_id = ? AND question_id = ?', [$box + 1, $this->due($box + 1), Clock::db(), $uid, $qid]);
    }

    private function lapse(string $uid, string $qid): void
    {
        $this->db->exec('UPDATE review_items SET box = 0, lapses = lapses + 1, due_at = ?, last_reviewed_at = ? WHERE user_id = ? AND question_id = ?', [$this->due(0), Clock::db(), $uid, $qid]);
    }

    /** The question, if this person may see its answer now. @return array<string, mixed>|null */
    private function allowed(string $uid, string $questionId): ?array
    {
        $row = $this->db->one('SELECT q.id, q.quiz_version_id, v.quiz_id, z.created_by FROM questions q JOIN quiz_versions v ON v.id = q.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id
            WHERE q.id = ? AND ' . self::VISIBLE, [$questionId, $uid]);
        if ($row === null || !$this->quizzes->settings($row['quiz_version_id'])['show_answers_after_submit']) { return null; }
        if ($row['created_by'] === $uid) { return $row; }
        return $this->db->one("SELECT 1 FROM quiz_attempts WHERE user_id = ? AND quiz_version_id = ? AND status = 'submitted' LIMIT 1", [$uid, $row['quiz_version_id']]) === null ? null : $row;
    }

    /** "I know it" / "show me again" on a flashcard. Self-reported: it moves the schedule and earns nothing. @return array{saved: bool} */
    public function answer(Principal $u, string $questionId, bool $known): array
    {
        $row = $this->allowed($u->userId, $questionId) ?? throw HttpException::notFound('Card not found.');
        if (!$this->available() || !$this->prefs($u->userId)['enabled']) { return ['saved' => false]; }
        $this->db->transaction(function () use ($u, $questionId, $known, $row): void {
            $item = $this->db->one('SELECT box FROM review_items WHERE user_id = ? AND question_id = ? FOR UPDATE', [$u->userId, $questionId]);
            if ($item === null) { if (!$known) { $this->insert($u->userId, $questionId, 'flashcard'); } }
            elseif ($known) { $this->advance($u->userId, $questionId, (int) $item['box']); }
            else { $this->lapse($u->userId, $questionId); }
            $this->events->record($u->userId, 'review_answered', $u->sessionId, 'question', $questionId, ['known' => $known, 'quizId' => $row['quiz_id']]);
        });
        return ['saved' => true];
    }

    public function remove(string $uid, string $questionId): void
    {
        $this->requireTables();
        if ($this->db->exec('DELETE FROM review_items WHERE user_id = ? AND question_id = ?', [$uid, $questionId]) === 0) { throw HttpException::notFound('Card not found.'); }
    }

    /** UTC database time of the last Tehran midnight, plus whole days. */
    private function dayStart(int $days = 0): string
    {
        $d = Clock::now()->setTimezone(new \DateTimeZone(self::ZONE))->setTime(0, 0)->modify("$days days");
        return Clock::db($d->setTimezone(new \DateTimeZone('UTC')));
    }

    private function reviewedToday(string $uid): int
    {
        return (int) $this->db->value("SELECT COUNT(DISTINCT entity_id) FROM analytics_events WHERE user_id = ? AND event_name = 'review_answered' AND occurred_at >= ?", [$uid, $this->dayStart()]);
    }

    /** @return list<array<string, mixed>> notebook rows joined to their question, newest due first */
    private function items(string $uid, bool $dueOnly, ?string $subjectId, int $limit): array
    {
        if (!$this->available()) { return []; }
        $where = 'i.user_id = ? AND ' . self::VISIBLE;
        $params = [$uid, $uid];
        if ($dueOnly) { $where .= ' AND i.due_at <= ?'; $params[] = Clock::db(); }
        if ($subjectId !== null) { $where .= ' AND z.subject_id = ?'; $params[] = $subjectId; }
        return $this->db->all("SELECT i.question_id, i.box, i.lapses, i.due_at, v.quiz_id, q.quiz_version_id, z.title, z.subject_id FROM review_items i
            JOIN questions q ON q.id = i.question_id JOIN quiz_versions v ON v.id = q.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id
            WHERE $where ORDER BY i.due_at, i.question_id LIMIT $limit", $params);
    }

    /** @param list<array{question_id: string, quiz_id: string, quiz_version_id: string, title: string, box?: mixed, due_at?: mixed}> $rows @return list<array<string, mixed>> */
    private function cards(array $rows): array
    {
        $versions = [];
        $out = [];
        foreach ($rows as $r) {
            $vid = $r['quiz_version_id'];
            if (!$this->quizzes->settings($vid)['show_answers_after_submit']) { continue; }
            $versions[$vid] ??= ['questions' => array_column($this->quizzes->questionRows($vid), null, 'id'), 'language' => $this->quizzes->language($vid)];
            $q = $versions[$vid]['questions'][$r['question_id']];
            $meta = json_decode((string) $q['metadata'], true) ?: [];
            $texts = array_column($q['options'], 'option_text');
            $choices = []; $back = [];
            switch ($q['question_type']) {
                case 'matching':
                    $choices = $texts;
                    $back = array_map(static fn(array $o): string => $o['option_text'] . ' = ' . $o['match'], $q['options']);
                    break;
                case 'ordering':
                    $choices = $texts;
                    sort($choices);
                    $back = $texts;
                    break;
                case 'short_answer':
                case 'fill_blank':
                    $back = $texts;
                    break;
                default:
                    $choices = $q['question_type'] === 'true_false' ? [] : $texts;
                    $back = array_values(array_column(array_filter($q['options'], static fn(array $o): bool => (bool) $o['is_correct']), 'option_text'));
            }
            $out[] = ['questionId' => $q['id'], 'quizId' => $r['quiz_id'], 'quizTitle' => $r['title'], 'type' => $q['question_type'], 'prompt' => $q['prompt'],
                'choices' => $choices, 'answer' => $back, 'explanation' => $q['explanation'], 'topic' => $meta['topic'] ?? null, 'language' => $versions[$vid]['language'],
                'box' => isset($r['box']) ? (int) $r['box'] : null, 'dueAt' => isset($r['due_at']) ? Clock::iso($r['due_at']) : null];
        }
        return $out;
    }

    /** scope "due": today's queue within the daily limit; "all": the whole notebook; "quiz": flashcards of one quiz. @return array<string, mixed> */
    public function deck(Principal $u, string $scope, ?string $quizId, ?string $subjectId): array
    {
        if ($scope === 'quiz') {
            if ($quizId === null) { throw HttpException::validation([['field' => 'quizId', 'message' => 'Required.']]); }
            $z = $this->db->one('SELECT z.id AS quiz_id, z.title, z.current_version_id AS quiz_version_id FROM quizzes z WHERE z.id = ? AND z.current_version_id IS NOT NULL AND ' . self::VISIBLE, [$quizId, $u->userId])
                ?? throw HttpException::notFound('Quiz not found.');
            $rows = [];
            foreach ($this->db->all('SELECT id FROM questions WHERE quiz_version_id = ? ORDER BY position', [$z['quiz_version_id']]) as $q) {
                if ($this->allowed($u->userId, $q['id']) !== null) { $rows[] = ['question_id' => $q['id']] + $z; }
            }
            return ['cards' => $this->cards($rows)];
        }
        $limit = 200;
        if ($scope === 'due') {
            $prefs = $this->prefs($u->userId);
            $limit = $prefs['enabled'] ? max(0, $prefs['dailyCap'] - $this->reviewedToday($u->userId)) : 0;
        }
        return ['cards' => $limit === 0 ? [] : $this->cards($this->items($u->userId, $scope === 'due', $subjectId, $limit))];
    }

    /** @return array<string, mixed> */
    public function summary(Principal $u): array
    {
        $due = 0; $total = 0;
        if ($this->available()) {
            $r = $this->db->one('SELECT COUNT(*) AS n, COALESCE(SUM(i.due_at <= ?), 0) AS d FROM review_items i JOIN questions q ON q.id = i.question_id JOIN quiz_versions v ON v.id = q.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id
                WHERE i.user_id = ? AND ' . self::VISIBLE, [Clock::db(), $u->userId, $u->userId]);
            $total = (int) $r['n']; $due = (int) $r['d'];
        }
        $prefs = $this->prefs($u->userId);
        $today = $this->reviewedToday($u->userId);
        return ['available' => $this->available(), 'due' => $prefs['enabled'] ? min($due, max(0, $prefs['dailyCap'] - $today)) : 0, 'total' => $total, 'reviewedToday' => $today] + $prefs;
    }

    /**
     * Days in a row with some learning, forgiving one rest day in any seven. Separate from the official streak: it exists only
     * to encourage, so a missed day is not a reset.
     */
    private function gentleStreak(string $uid): int
    {
        $zone = new \DateTimeZone(self::ZONE);
        $days = [];
        foreach ($this->db->all("SELECT occurred_at FROM analytics_events WHERE user_id = ? AND event_name IN ('quiz_submitted','assignment_completed','task_completed','focus_completed','review_answered') AND occurred_at >= ?", [$uid, Clock::plus('-120 days')]) as $r) {
            $days[(new \DateTimeImmutable($r['occurred_at'], new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d')] = true;
        }
        $d = Clock::now()->setTimezone($zone)->setTime(0, 0);
        if (!isset($days[$d->format('Y-m-d')])) { $d = $d->modify('-1 day'); }
        $count = 0; $sinceRest = 7;
        while (true) {
            if (isset($days[$d->format('Y-m-d')])) { $count++; $sinceRest++; }
            elseif ($sinceRest >= 6 && isset($days[$d->modify('-1 day')->format('Y-m-d')])) { $sinceRest = 0; }
            else { return $count; }
            $d = $d->modify('-1 day');
        }
    }

    /** The "five minutes today" card, exam countdowns and the next step with its reason. @return array<string, mixed> */
    public function today(Principal $u): array
    {
        $summary = $this->summary($u);
        $task = $this->db->one("SELECT id, title, due_at FROM tasks WHERE user_id = ? AND status IN ('pending','in_progress') ORDER BY (due_at IS NULL), due_at, created_at LIMIT 1", [$u->userId]);
        $taskDone = (int) $this->db->value("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND status = 'completed' AND completed_at >= ?", [$u->userId, $this->dayStart()]) > 0;
        $cards = min(self::MISSION_CARDS, $summary['due'] + min(self::MISSION_CARDS, $summary['reviewedToday']));

        $exams = [];
        foreach (array_slice($this->academic->exams($u, 'upcoming'), 0, 10) as $e) {
            $days = (int) floor((Clock::ms((string) Clock::parseIso($e['examAt'])) - Clock::ms($this->dayStart())) / 86400000);
            $review = $e['subjectId'] === null ? 0 : count($this->items($u->userId, false, $e['subjectId'], 100));
            $exams[] = ['id' => $e['id'], 'title' => $e['title'], 'examAt' => $e['examAt'], 'subjectId' => $e['subjectId'], 'daysLeft' => max(0, $days), 'reviewCount' => $review];
        }

        return [
            'mission' => ['cards' => $cards, 'reviewed' => min($cards, $summary['reviewedToday']), 'taskDone' => $taskDone,
                'task' => $task === null ? null : ['id' => $task['id'], 'title' => $task['title'], 'dueAt' => Clock::iso($task['due_at'])],
                'done' => ($cards === 0 || $summary['reviewedToday'] >= $cards) && ($taskDone || $task === null) && ($cards > 0 || $taskDone)],
            'streak' => $this->gentleStreak($u->userId),
            'review' => $summary,
            'exams' => $exams,
            'next' => $this->nextStep($u, $summary, $exams),
        ];
    }

    /** First rule that applies wins; the code of the rule is the reason shown to the student. @return array<string, mixed> */
    private function nextStep(Principal $u, array $summary, array $exams): array
    {
        foreach ($exams as $e) {
            if ($e['daysLeft'] <= 3) { return ['reason' => 'exam_soon', 'title' => $e['title'], 'days' => $e['daysLeft'], 'subjectId' => $e['subjectId'], 'reviewCount' => $e['reviewCount'], 'id' => $e['id']]; }
        }
        if ($summary['due'] > 0) { return ['reason' => 'review_due', 'count' => $summary['due']]; }
        $overdue = $this->db->one("SELECT id, title FROM tasks WHERE user_id = ? AND status IN ('pending','in_progress') AND due_at < ? ORDER BY due_at LIMIT 1", [$u->userId, Clock::db()]);
        if ($overdue !== null) { return ['reason' => 'task_overdue', 'title' => $overdue['title'], 'id' => $overdue['id']]; }
        $weak = $this->db->one("SELECT s.id, s.name, ROUND(AVG(a.percentage)) AS pct FROM quiz_attempts a JOIN quiz_versions v ON v.id = a.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id JOIN subjects s ON s.id = z.subject_id
            WHERE a.user_id = ? AND a.status = 'submitted' AND a.submitted_at >= ? GROUP BY s.id, s.name HAVING AVG(a.percentage) < 60 ORDER BY AVG(a.percentage), s.id LIMIT 1", [$u->userId, Clock::plus('-30 days')]);
        if ($weak !== null) { return ['reason' => 'weak_subject', 'title' => $weak['name'], 'subjectId' => $weak['id'], 'percentage' => (int) $weak['pct']]; }
        return ['reason' => 'none'];
    }
}
