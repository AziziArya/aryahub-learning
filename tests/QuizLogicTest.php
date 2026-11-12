<?php
declare(strict_types=1);

use AryaHub\Modules\Quiz\QuizSchema;
use AryaHub\Modules\Quiz\Scorer;

/** Pure logic: no database. */
final class QuizLogicTest extends TestCase
{
    private function def(array $over = []): array
    {
        return $over + ['title' => 'T', 'questions' => [['type' => 'single_choice', 'prompt' => 'P', 'options' => [['text' => 'A', 'correct' => true], ['text' => 'B']]]]];
    }

    /** @return list<string> paths with issues */
    private function paths(mixed $d): array { return array_column(QuizSchema::validate($d), 'path'); }

    public function testAMinimalAndAFullDefinitionAreValid(): void
    {
        $this->assertSame([], QuizSchema::validate($this->def()));
        $full = $this->def(['schema_version' => 1, 'description' => 'd', 'difficulty' => 'hard', 'estimated_duration_minutes' => 30,
            'settings' => ['time_limit_seconds' => 600, 'shuffle_questions' => true, 'shuffle_options' => true, 'show_answers_after_submit' => false, 'max_attempts' => 3, 'passing_percentage' => 60],
            'questions' => [['id' => 'a', 'type' => 'true_false', 'prompt' => 'x', 'correct_answer' => true, 'points' => 5, 'difficulty' => 'easy'], ['type' => 'short_answer', 'prompt' => 'y', 'accepted_answers' => ['one', 'uno'], 'case_sensitive' => true]]]);
        $this->assertSame([], QuizSchema::validate($full));
    }

    public function testStructuralProblemsAreReportedWithPaths(): void
    {
        $this->assertSame([''], $this->paths('nope'));
        $this->assertSame([''], $this->paths([1, 2]));
        $this->assertTrue(in_array('title', $this->paths(['questions' => $this->def()['questions']]), true));
        $this->assertTrue(in_array('questions', $this->paths(['title' => 'T', 'questions' => []]), true));
        $this->assertTrue(in_array('questions', $this->paths(['title' => 'T']), true));
        $this->assertTrue(in_array('surprise', $this->paths($this->def(['surprise' => 1])), true), 'unknown top-level field');
        $this->assertTrue(in_array('schema_version', $this->paths($this->def(['schema_version' => 2])), true));
        $this->assertTrue(in_array('difficulty', $this->paths($this->def(['difficulty' => 'nightmare'])), true));
        $this->assertTrue(in_array('settings.hack', $this->paths($this->def(['settings' => ['hack' => true]])), true));
        $this->assertTrue(in_array('settings.time_limit_seconds', $this->paths($this->def(['settings' => ['time_limit_seconds' => 3]])), true));
        $this->assertTrue(in_array('settings.passing_percentage', $this->paths($this->def(['settings' => ['passing_percentage' => 101]])), true));
        $this->assertTrue(in_array('settings.shuffle_options', $this->paths($this->def(['settings' => ['shuffle_options' => 'yes']])), true));
    }

    public function testQuestionRulesPerType(): void
    {
        $q = fn(array $x) => $this->paths($this->def(['questions' => [$x]]));
        $this->assertTrue(in_array('questions[0].type', $q(['type' => 'essay', 'prompt' => 'p']), true));
        $this->assertTrue(in_array('questions[0].prompt', $q(['type' => 'true_false', 'correct_answer' => true]), true));
        $this->assertTrue(in_array('questions[0].options', $q(['type' => 'single_choice', 'prompt' => 'p', 'options' => [['text' => 'A', 'correct' => true]]]), true), 'needs 2+ options');
        $this->assertTrue(in_array('questions[0].options', $q(['type' => 'single_choice', 'prompt' => 'p', 'options' => [['text' => 'A', 'correct' => true], ['text' => 'B', 'correct' => true]]]), true), 'exactly one correct');
        $this->assertTrue(in_array('questions[0].options', $q(['type' => 'single_choice', 'prompt' => 'p', 'options' => [['text' => 'A'], ['text' => 'B']]]), true), 'none correct');
        $this->assertTrue(in_array('questions[0].options', $q(['type' => 'multiple_choice', 'prompt' => 'p', 'options' => [['text' => 'A'], ['text' => 'B']]]), true), 'needs one correct');
        $this->assertTrue(in_array('questions[0].options[1].text', $q(['type' => 'single_choice', 'prompt' => 'p', 'options' => [['text' => 'A', 'correct' => true], ['text' => ' a ']]]), true), 'duplicate option text');
        $this->assertTrue(in_array('questions[0].options[0].extra', $q(['type' => 'single_choice', 'prompt' => 'p', 'options' => [['text' => 'A', 'correct' => true, 'extra' => 1], ['text' => 'B']]]), true));
        $this->assertTrue(in_array('questions[0].correct_answer', $q(['type' => 'true_false', 'prompt' => 'p']), true));
        $this->assertTrue(in_array('questions[0].correct_answer', $q(['type' => 'true_false', 'prompt' => 'p', 'correct_answer' => 'true']), true), 'must be a real boolean');
        $this->assertTrue(in_array('questions[0].options', $q(['type' => 'true_false', 'prompt' => 'p', 'correct_answer' => true, 'options' => []]), true), 'not allowed for true_false');
        $this->assertTrue(in_array('questions[0].accepted_answers', $q(['type' => 'short_answer', 'prompt' => 'p']), true));
        $this->assertTrue(in_array('questions[0].accepted_answers[1]', $q(['type' => 'short_answer', 'prompt' => 'p', 'accepted_answers' => ['Yes', ' yes ']]), true), 'duplicates after normalisation');
        $this->assertTrue(in_array('questions[0].correct_answer', $q(['type' => 'short_answer', 'prompt' => 'p', 'accepted_answers' => ['x'], 'correct_answer' => true]), true));
        $this->assertTrue(in_array('questions[0].points', $q(['type' => 'true_false', 'prompt' => 'p', 'correct_answer' => true, 'points' => 0]), true));
        $this->assertTrue(in_array('questions[0].points', $q(['type' => 'true_false', 'prompt' => 'p', 'correct_answer' => true, 'points' => '2']), true));
    }

    public function testQuestionIdsMustBeUniqueAndSafe(): void
    {
        $tf = fn(string $id) => ['id' => $id, 'type' => 'true_false', 'prompt' => 'p', 'correct_answer' => true];
        $this->assertTrue(in_array('questions[1].id', $this->paths($this->def(['questions' => [$tf('a'), $tf('a')]])), true));
        $this->assertTrue(in_array('questions[0].id', $this->paths($this->def(['questions' => [$tf('has space')]])), true));
        $this->assertTrue(in_array('questions[0].id', $this->paths($this->def(['questions' => [$tf("x'; DROP")]])), true));
    }

    public function testLimitsAreEnforced(): void
    {
        $tf = ['type' => 'true_false', 'prompt' => 'p', 'correct_answer' => true];
        $this->assertTrue(in_array('questions', $this->paths($this->def(['questions' => array_fill(0, 201, $tf)])), true));
        $this->assertSame([], QuizSchema::validate($this->def(['questions' => array_fill(0, 200, $tf)])));
        $this->assertTrue(in_array('title', $this->paths($this->def(['title' => str_repeat('x', 201)])), true));
        $this->assertTrue(in_array('questions[0].prompt', $this->paths($this->def(['questions' => [['type' => 'true_false', 'prompt' => str_repeat('x', 2001), 'correct_answer' => true]]])), true));
    }

    public function testNormalizeFillsDefaultsAndIsIdempotent(): void
    {
        $n = QuizSchema::normalize($this->def(['title' => '  Spaced  ']));
        $this->assertSame('Spaced', $n['title']);
        $this->assertSame(['time_limit_seconds' => null, 'shuffle_questions' => false, 'shuffle_options' => false, 'show_answers_after_submit' => true, 'max_attempts' => null, 'passing_percentage' => null], $n['settings']);
        $this->assertSame('q1', $n['questions'][0]['id']);
        $this->assertSame(1, $n['questions'][0]['points']);
        $this->assertSame([], QuizSchema::validate($n), 'normalised output is itself valid');
        $this->assertSame($n, QuizSchema::normalize($n));
    }

    public function testAutoGeneratedIdsNeverCollideWithExplicitOnes(): void
    {
        $tf = fn(?string $id) => array_filter(['id' => $id, 'type' => 'true_false', 'prompt' => 'p', 'correct_answer' => true]);
        $n = QuizSchema::normalize($this->def(['questions' => [$tf('q2'), $tf(null)]]));   // second question would auto-name itself q2
        $this->assertTrue($n['questions'][0]['id'] !== $n['questions'][1]['id']);
    }

    // ---- scorer ----

    private function q(string $id, string $type, array $opts, int $points = 1, bool $cs = false): array
    {
        return ['id' => $id, 'type' => $type, 'points' => $points, 'case_sensitive' => $cs, 'options' => array_map(fn($o, $i) => ['id' => "$id-o$i", 'text' => $o[0], 'is_correct' => $o[1]], $opts, array_keys($opts))];
    }

    public function testChoiceQuestionsAreAllOrNothing(): void
    {
        $qs = [$this->q('a', 'single_choice', [['x', false], ['y', true]], 3), $this->q('b', 'multiple_choice', [['x', true], ['y', false], ['z', true]], 2)];
        $r = Scorer::score($qs, ['a' => ['optionIds' => ['a-o1']], 'b' => ['optionIds' => ['b-o0', 'b-o2']]]);
        $this->assertSame([5, 5, 100.0, 2, 0, 0], [$r['score'], $r['maxScore'], $r['percentage'], $r['correct'], $r['incorrect'], $r['unanswered']]);
        $partial = Scorer::score($qs, ['a' => ['optionIds' => ['a-o0']], 'b' => ['optionIds' => ['b-o0']]]);
        $this->assertSame([0, 0, 2], [$partial['score'], $partial['correct'], $partial['incorrect']], 'a partial multiple-choice selection earns nothing');
        $extra = Scorer::score([$qs[1]], ['b' => ['optionIds' => ['b-o0', 'b-o1', 'b-o2']]]);
        $this->assertSame(0, $extra['score'], 'selecting everything is not correct');
    }

    public function testUnansweredIncorrectAndPercentageRounding(): void
    {
        $qs = [$this->q('a', 'single_choice', [['x', true], ['y', false]]), $this->q('b', 'single_choice', [['x', true], ['y', false]]), $this->q('c', 'single_choice', [['x', true], ['y', false]])];
        $r = Scorer::score($qs, ['a' => ['optionIds' => ['a-o0']], 'b' => ['optionIds' => ['b-o1']]]);
        $this->assertSame([1, 1, 1, 33.33], [$r['correct'], $r['incorrect'], $r['unanswered'], $r['percentage']]);
        $this->assertSame('unanswered', $r['perQuestion']['c']['status']);
        $this->assertSame(0.0, Scorer::score($qs, [])['percentage']);
        $this->assertSame(0, Scorer::score($qs, ['a' => ['optionIds' => []]])['correct'], 'empty selection = unanswered');
    }

    public function testAnOptionFromAnotherQuestionNeverScores(): void
    {
        $qs = [$this->q('a', 'single_choice', [['x', true], ['y', false]]), $this->q('b', 'single_choice', [['x', true], ['y', false]])];
        $r = Scorer::score($qs, ['a' => ['optionIds' => ['b-o0']]]);
        $this->assertSame(0, $r['correct']);
        $this->assertSame('incorrect', $r['perQuestion']['a']['status']);
    }

    public function testShortAnswerNormalisation(): void
    {
        $sa = fn(array $acc, bool $cs = false) => $this->q('s', 'short_answer', array_map(fn($a) => [$a, true], $acc), 1, $cs);
        $ok = fn(array $q, string $given) => Scorer::score([$q], ['s' => ['text' => $given]])['correct'] === 1;
        $this->assertTrue($ok($sa(['HTTPS']), '  https  '));
        $this->assertTrue($ok($sa(['New   York']), 'new york'));
        $this->assertFalse($ok($sa(['New York'], true), 'new york'), 'case_sensitive is honoured');
        $this->assertTrue($ok($sa(['New York'], true), 'New York'));
        $this->assertTrue($ok($sa(['یک']), 'يك'), 'Arabic yeh/kaf match Persian');
        $this->assertTrue($ok($sa(['می‌رود']), 'میرود'), 'zero-width non-joiner is ignored');
        $this->assertTrue($ok($sa(['one', 'uno']), 'UNO'));
        $this->assertFalse($ok($sa(['443']), '4 4 3'));
        $this->assertSame('unanswered', Scorer::score([$sa(['x'])], ['s' => ['text' => '   ']])['perQuestion']['s']['status']);
    }
}
