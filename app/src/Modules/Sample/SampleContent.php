<?php
declare(strict_types=1);

namespace AryaHub\Modules\Sample;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Quiz\QuizService;

/**
 * Persian sample content for trying the platform: subjects, topics, assignments, exams, text resources and small official quizzes.
 * Every title and name starts with PREFIX, so it is recognisable. Idempotent: an item that exists under its title (whatever its
 * status) is left alone. It creates no accounts and no student activity, and it removes nothing (archive items in the admin pages).
 * Never run automatically: only bin/seed-sample.php calls it.
 */
final class SampleContent
{
    public const PREFIX = 'نمونه: ';

    public function __construct(private readonly Database $db, private readonly QuizService $quizzes) {}

    /** @return array<string, int> how many items were created, per kind */
    public function run(Principal $admin): array
    {
        if (!$admin->isAdmin()) { throw HttpException::forbidden('Sample content is created by an administrator.'); }
        $made = ['subjects' => 0, 'topics' => 0, 'resources' => 0, 'assignments' => 0, 'exams' => 0, 'quizzes' => 0];
        $math = $this->ensure('subjects', 'name', 'ریاضی', ['description' => 'درس نمونه'], $made);
        $science = $this->ensure('subjects', 'name', 'علوم', ['description' => 'درس نمونه'], $made);
        $fractions = $this->ensure('topics', 'name', 'کسرها', ['subject_id' => $math], $made);
        $cells = $this->ensure('topics', 'name', 'یاخته', ['subject_id' => $science], $made);

        $own = ['created_by' => $admin->userId, 'status' => 'published', 'visibility' => 'platform'];
        $inMath = $own + ['subject_id' => $math, 'topic_id' => $fractions];
        $inScience = $own + ['subject_id' => $science, 'topic_id' => $cells];

        $this->ensure('resources', 'title', 'مرور کسرها', $inMath + ['resource_type' => 'text', 'description' => 'کسر از دو بخش صورت و مخرج ساخته می‌شود. برای جمع دو کسر، ابتدا مخرج‌ها را یکی کنید.'], $made);
        $this->ensure('resources', 'title', 'آشنایی با یاخته', $inScience + ['resource_type' => 'text', 'description' => 'یاخته کوچک‌ترین واحد زندهٔ بدن است. هسته فعالیت‌های یاخته را کنترل می‌کند.'], $made);

        $this->ensure('assignments', 'title', 'تمرین جمع کسرها', $inMath + ['description' => 'پنج تمرین جمع کسر حل کنید.', 'assigned_at' => Clock::db(), 'due_at' => Clock::plus('+7 days')], $made);
        $this->ensure('assignments', 'title', 'رسم شکل یاخته', $inScience + ['description' => 'یک یاخته بکشید و سه بخش آن را نام‌گذاری کنید.', 'assigned_at' => Clock::db(), 'due_at' => Clock::plus('+10 days')], $made);

        $this->ensure('exams', 'title', 'آزمون میان‌دورهٔ ریاضی', $inMath + ['description' => 'فصل کسرها', 'exam_at' => Clock::plus('+14 days'), 'duration_minutes' => 45], $made);
        $this->ensure('exams', 'title', 'آزمون علوم', $inScience + ['description' => 'فصل یاخته', 'exam_at' => Clock::plus('+21 days'), 'duration_minutes' => 30], $made);

        foreach (self::quizDefinitions() as [$subject, $topic, $def]) {
            if ($this->db->one('SELECT 1 FROM quizzes WHERE title = ? AND quiz_type = \'official\'', [$def['title']]) !== null) { continue; }
            $q = $this->quizzes->create($admin, 'official', $def, $subject === 'math' ? $math : $science, $topic === 'fractions' ? $fractions : $cells);
            $this->quizzes->publish($q['quizId'], $admin);
            $made['quizzes']++;
        }
        return $made;
    }

    /**
     * Finds a row by its prefixed title (topics: inside their subject) or creates it. @param array<string, mixed> $columns
     * @param array<string, int> $made
     */
    private function ensure(string $table, string $key, string $label, array $columns, array &$made): string
    {
        $title = self::PREFIX . $label;
        $found = $table === 'topics'
            ? $this->db->value('SELECT id FROM topics WHERE name = ? AND subject_id = ?', [$title, $columns['subject_id']])
            : $this->db->value("SELECT id FROM $table WHERE $key = ?", [$title]);
        if ($found !== null) { return (string) $found; }
        $id = Ids::uuidv7();
        $row = ['id' => $id, $key => $title] + $columns + ['created_at' => Clock::db(), 'updated_at' => Clock::db()];
        $this->db->exec("INSERT INTO $table (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
        $made[$table]++;
        return $id;
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
    public static function quizDefinitions(): array
    {
        $quiz = static fn(string $title, array $questions): array => ['title' => self::PREFIX . $title, 'description' => 'آزمون کوتاه نمونه', 'difficulty' => 'easy', 'estimated_duration_minutes' => 5, 'settings' => [], 'questions' => $questions];
        $single = static fn(string $id, string $prompt, string $right, array $wrong, string $why): array => ['id' => $id, 'type' => 'single_choice', 'prompt' => $prompt, 'explanation' => $why,
            'options' => [['text' => $wrong[0]], ['text' => $right, 'correct' => true], ['text' => $wrong[1]]]];
        $truth = static fn(string $id, string $prompt, bool $answer, string $why): array => ['id' => $id, 'type' => 'true_false', 'prompt' => $prompt, 'correct_answer' => $answer, 'explanation' => $why];
        return [
            ['math', 'fractions', $quiz('کسرها', [
                $single('q1', 'حاصل یک‌دوم به‌علاوهٔ یک‌چهارم کدام است؟', 'سه‌چهارم', ['دوششم', 'یک‌هشتم'], 'یک‌دوم برابر دوچهارم است.'),
                $truth('q2', 'دوچهارم با یک‌دوم برابر است.', true, 'صورت و مخرج را بر دو تقسیم کنید.'),
                $single('q3', 'در کسر سه‌پنجم، مخرج کدام است؟', 'پنج', ['سه', 'هشت'], 'مخرج عدد پایین کسر است.'),
            ])],
            ['science', 'cells', $quiz('یاخته', [
                $single('q1', 'کدام بخش فعالیت‌های یاخته را کنترل می‌کند؟', 'هسته', ['غشا', 'سیتوپلاسم'], 'هسته مرکز کنترل است.'),
                $truth('q2', 'یاخته با چشم غیرمسلح همیشه دیده می‌شود.', false, 'بیشتر یاخته‌ها بسیار کوچک‌اند.'),
                $single('q3', 'کدام بخش دور یاخته را گرفته است؟', 'غشا', ['هسته', 'ریبوزوم'], 'غشا ورود و خروج مواد را کنترل می‌کند.'),
            ])],
        ];
    }
}
