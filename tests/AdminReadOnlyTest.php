<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/** The administrator account reads and manages; it does not take quizzes, rate them or earn points. */
final class AdminReadOnlyTest extends ApiTestCase
{
    public function testTheAdministratorCannotTakeOrRateAQuizAndEarnsNothing(): void
    {
        $adm = $this->admin(); $s = $this->student('s@example.test');
        $official = $this->publishQuiz($adm);
        $community = $this->json($s->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
        $this->json($s->post("/api/my/quizzes/$community/submit-for-review"));
        $this->json($adm->post("/api/admin/moderation/quizzes/$community/approve", []));
        $earned = $this->xpOf('s@example.test');

        $refused = fn($r) => $this->assertSame('ADMIN_READ_ONLY', $this->json($r, 403)['error']['code']);
        $refused($adm->post("/api/quizzes/$official/attempts"));
        $refused($adm->post("/api/quizzes/$community/rating", ['rating' => 5]));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_attempts'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM quiz_ratings'));

        // an attempt that was already open when the rule arrived
        $this->db->exec("UPDATE users SET role = 'student' WHERE email = 'admin@example.test'");
        $open = $this->json($adm->post("/api/quizzes/$community/attempts"), 201)['attempt'];
        $this->db->exec("UPDATE users SET role = 'admin' WHERE email = 'admin@example.test'");
        $refused($adm->put("/api/attempts/{$open['attemptId']}/answers/{$open['questions'][0]['id']}", ['answer' => null]));
        $refused($adm->post("/api/attempts/{$open['attemptId']}/submit"));

        // reading, previewing and managing stay open
        $this->json($adm->get('/api/quizzes'));
        $this->json($adm->get("/api/quizzes/$official"));
        $this->json($adm->get("/api/admin/quizzes/$official/versions/1/preview"));
        $this->json($adm->get('/api/admin/quizzes'));

        // work in the workspace is allowed and simply pays nothing
        $task = $this->json($adm->post('/api/workspace/tasks', ['title' => 'Mark homework']), 201)['task'];
        $this->json($adm->patch("/api/workspace/tasks/{$task['id']}", ['status' => 'completed']));
        $this->assertSame(0, $this->xpOf('admin@example.test'));
        $this->assertSame($earned, $this->xpOf('s@example.test'));
        $this->takeQuiz($s, $official);
        $this->assertTrue($this->xpOf('s@example.test') > $earned, 'students are unchanged');
    }
}
