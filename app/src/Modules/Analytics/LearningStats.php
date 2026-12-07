<?php
declare(strict_types=1);

namespace AryaHub\Modules\Analytics;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;

/**
 * Aggregates over submitted attempts of students for the admin: which questions and topics are hard, slow or often changed.
 * No user id, name or answer text is returned. Time and change counts come from the answer history (migration 010) and stay
 * empty without it.
 */
final class LearningStats
{
    private const LIMIT = 15;
    private const SUBMITTED = "FROM quiz_answers n JOIN quiz_attempts a ON a.id = n.attempt_id AND a.status = 'submitted' AND a.submitted_at >= ?
        JOIN users u ON u.id = a.user_id AND u.role = 'student' JOIN questions q ON q.id = n.question_id JOIN quiz_versions v ON v.id = q.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id";

    public function __construct(private readonly Database $db) {}

    /** @return array<string, mixed> */
    public function summary(int $days): array
    {
        $since = Clock::plus("-$days days");
        $hardest = $this->db->all('SELECT q.id, q.prompt, z.title, COUNT(*) AS answers, ROUND(100 * SUM(n.is_correct = 1) / COUNT(*)) AS pct ' . self::SUBMITTED
            . ' GROUP BY q.id, q.prompt, z.title ORDER BY pct, answers DESC, q.id LIMIT ' . self::LIMIT, [$since]);
        $weak = $this->db->all('SELECT s.name AS subject, t.name AS topic, COUNT(*) AS answers, ROUND(100 * SUM(n.is_correct = 1) / COUNT(*)) AS pct ' . self::SUBMITTED
            . ' JOIN subjects s ON s.id = z.subject_id LEFT JOIN topics t ON t.id = z.topic_id GROUP BY s.id, s.name, t.id, t.name ORDER BY pct, answers DESC, s.id LIMIT ' . self::LIMIT, [$since]);

        $history = $this->db->value("SELECT 1 FROM schema_migrations WHERE name LIKE '010\\_%'") !== null;
        $slow = []; $changed = [];
        if ($history) {
            $base = "FROM answer_saves h JOIN questions q ON q.id = h.question_id JOIN quiz_versions v ON v.id = q.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id
                JOIN quiz_attempts a ON a.id = h.attempt_id JOIN users u ON u.id = a.user_id AND u.role = 'student' WHERE h.saved_at >= ?";
            $slow = $this->db->all("SELECT q.id, q.prompt, z.title, COUNT(*) AS answers, ROUND(AVG(x.ms) / 1000) AS seconds FROM
                (SELECT h.attempt_id, h.question_id, SUM(h.visible_ms) AS ms $base AND h.visible_ms IS NOT NULL GROUP BY h.attempt_id, h.question_id) x
                JOIN questions q ON q.id = x.question_id JOIN quiz_versions v ON v.id = q.quiz_version_id JOIN quizzes z ON z.id = v.quiz_id GROUP BY q.id, q.prompt, z.title ORDER BY seconds DESC, q.id LIMIT " . self::LIMIT, [$since]);
            $changed = $this->db->all("SELECT q.id, q.prompt, z.title, COUNT(*) AS changes $base AND h.action = 'change' GROUP BY q.id, q.prompt, z.title ORDER BY changes DESC, q.id LIMIT " . self::LIMIT, [$since]);
        }
        $row = static fn(array $r, string ...$numbers): array => ['questionId' => $r['id'], 'prompt' => mb_substr($r['prompt'], 0, 200), 'quizTitle' => $r['title']]
            + array_combine($numbers, array_map(static fn(string $k): int => (int) $r[$k], $numbers));
        return [
            'days' => $days, 'historyAvailable' => $history,
            'hardest' => array_map(static fn(array $r): array => $row($r, 'answers', 'pct'), $hardest),
            'slowest' => array_map(static fn(array $r): array => $row($r, 'answers', 'seconds'), $slow),
            'changed' => array_map(static fn(array $r): array => $row($r, 'changes'), $changed),
            'weak' => array_map(static fn(array $r): array => ['subject' => $r['subject'], 'topic' => $r['topic'], 'answers' => (int) $r['answers'], 'pct' => (int) $r['pct']], $weak),
        ];
    }
}
