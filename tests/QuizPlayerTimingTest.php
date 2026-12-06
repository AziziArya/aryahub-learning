<?php
declare(strict_types=1);

/** Static checks on how the quiz player measures time on screen (D3). The server side is in AnswerHistoryTest. */
final class QuizPlayerTimingTest extends TestCase
{
    private function src(string $rel): string { return (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/' . $rel); }

    public function testTheApiSendsVisibleMsOnlyWhenGiven(): void
    {
        $api = $this->src('api/quiz.js');
        $this->assertContains('saveAnswer: (attemptId, questionId, answer, visibleMs = null) => api.put(', $api);
        $this->assertContains('visibleMs === null ? { answer } : { answer, visibleMs }', $api);
    }

    public function testThePlayerCountsOnlyVisibleTimeOfTheShownQuestion(): void
    {
        $p = $this->src('pages/student/quiz-player.js');
        $this->assertContains("document.addEventListener('visibilitychange', onVisibility);", $p);
        $this->assertContains("document.removeEventListener('visibilitychange', onVisibility);", $p, 'the listener goes with the page');
        $this->assertContains("seen.since === null && document.visibilityState === 'visible'", $p, 'a hidden tab is not counted');
        $this->assertContains('showQuestion(q.id);', $p);
        $this->assertContains('await quizApi.saveAnswer(state.attempt.attemptId, q.id, answer, visibleMs);', $p);
        $this->assertContains('pendingMs[q.id] = Math.max(0, (pendingMs[q.id] ?? 0) - visibleMs);', $p, 'only a successful save resets the count');
        $this->assertSame(0, preg_match('/clearInterval\(timerId\)(?!; document\.removeEventListener)/', $p), 'every stop also removes the listener');
        $this->assertSame(0, preg_match('/visibleMs[^\n]*(score|correct|points)/i', $p), 'time on screen never feeds scoring');
    }
}
