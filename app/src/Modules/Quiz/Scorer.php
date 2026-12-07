<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

/**
 * The ONLY place a quiz is graded. Pure: the caller loads questions (with the answer key) from the database and the
 * student's saved answers; nothing the client sends is ever trusted as "correct" or "score".
 *
 * Rules (documented product decisions): every question is all-or-nothing; multiple_choice needs the EXACT set of correct options;
 * short_answer matches an accepted answer after normalisation (trim, collapse spaces, case-fold unless case_sensitive,
 * Arabic/Persian letter variants unified, zero-width joiners ignored). fill_blank is graded like short_answer.
 * matching needs every pair right and ordering needs the whole sequence right: no partial points.
 */
final class Scorer
{
    /**
     * @param list<array{id: string, type: string, points: int, case_sensitive?: bool, options: list<array{id: string, text: string, is_correct: bool}>}> $questions
     * @param array<string, array{optionIds?: list<string>, text?: string}> $answers keyed by question id
     * @return array{score: int, maxScore: int, percentage: float, correct: int, incorrect: int, unanswered: int, perQuestion: array<string, array{status: string, points: int}>}
     */
    public static function score(array $questions, array $answers): array
    {
        $score = 0; $max = 0; $c = 0; $w = 0; $u = 0; $per = [];
        foreach ($questions as $q) {
            $max += $q['points'];
            $a = $answers[$q['id']] ?? null;
            $status = self::grade($q, $a);
            if ($status === 'correct') { $score += $q['points']; $c++; }
            elseif ($status === 'incorrect') { $w++; }
            else { $u++; }
            $per[$q['id']] = ['status' => $status, 'points' => $status === 'correct' ? $q['points'] : 0];
        }
        return ['score' => $score, 'maxScore' => $max, 'percentage' => $max > 0 ? round($score / $max * 100, 2) : 0.0, 'correct' => $c, 'incorrect' => $w, 'unanswered' => $u, 'perQuestion' => $per];
    }

    /** @return 'correct'|'incorrect'|'unanswered' */
    private static function grade(array $q, ?array $a): string
    {
        if ($a === null) { return 'unanswered'; }
        if ($q['type'] === 'matching') {
            $given = $a['matches'] ?? [];
            if ($given === []) { return 'unanswered'; }
            foreach ($q['options'] as $o) { if (($given[$o['id']] ?? null) !== $o['key']) { return 'incorrect'; } }
            return 'correct';
        }
        if ($q['type'] === 'ordering') {
            $given = $a['order'] ?? [];
            if ($given === []) { return 'unanswered'; }
            return $given === array_column($q['options'], 'key') ? 'correct' : 'incorrect';   // options arrive in the correct order
        }
        if (in_array($q['type'], QuizSchema::TEXT_TYPES, true)) {
            $text = $a['text'] ?? '';
            if (!is_string($text) || trim($text) === '') { return 'unanswered'; }
            $cs = (bool) ($q['case_sensitive'] ?? false);
            $given = self::normalizeText($text, $cs);
            foreach ($q['options'] as $o) {
                if ($o['is_correct'] && self::normalizeText($o['text'], $cs) === $given) { return 'correct'; }
            }
            return 'incorrect';
        }
        $picked = array_values(array_unique($a['optionIds'] ?? []));
        if ($picked === []) { return 'unanswered'; }
        $valid = array_column($q['options'], 'id');
        $correct = [];
        foreach ($q['options'] as $o) { if ($o['is_correct']) { $correct[] = $o['id']; } }
        if (array_diff($picked, $valid) !== []) { return 'incorrect'; }   // an option from another question can never score
        $a1 = $picked; $b1 = $correct; sort($a1); sort($b1);
        return $a1 === $b1 ? 'correct' : 'incorrect';
    }

    public static function normalizeText(string $s, bool $caseSensitive = false): string
    {
        if (class_exists(\Normalizer::class)) { $s = \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s; }
        $s = strtr($s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ـ' => '', "\u{200C}" => '', "\u{200D}" => '']);
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        return $caseSensitive ? $s : mb_strtolower($s);
    }
}
