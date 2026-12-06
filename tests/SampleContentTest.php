<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

use AryaHub\Http\Principal;
use AryaHub\Modules\Sample\SampleContent;

/** The sample content: visible to students, recognisable, safe to run twice. */
final class SampleContentTest extends ApiTestCase
{
    public function testItIsCreatedOnceAndStudentsCanUseIt(): void
    {
        $this->admin();
        $actor = new Principal($this->userId('admin@example.test'), 'admin', 'cli');
        $seed = new SampleContent($this->db, $this->app['quizzes']);
        $this->assertSame(['subjects' => 2, 'topics' => 2, 'resources' => 2, 'assignments' => 2, 'exams' => 2, 'quizzes' => 2], $seed->run($actor));
        $this->assertSame(0, array_sum($seed->run($actor)), 'a second run creates nothing');
        foreach (['subjects' => 'name', 'topics' => 'name', 'resources' => 'title', 'assignments' => 'title', 'exams' => 'title', 'quizzes' => 'title'] as $table => $column) {
            $this->assertSame(2, $this->count("SELECT COUNT(*) FROM $table WHERE $column LIKE ?", [SampleContent::PREFIX . '%']), "$table are recognisable");
        }
        $s = $this->student('s@example.test', 'Some Student');
        $this->assertSame(2, count($this->json($s->get('/api/assignments'))['assignments']));
        $quizzes = $this->json($s->get('/api/quizzes'))['quizzes'];
        $this->assertSame(2, count($quizzes));
        $this->json($s->post('/api/quizzes/' . $quizzes[0]['id'] . '/attempts'), 201);
    }
}
