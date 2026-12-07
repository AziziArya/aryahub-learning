<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

/**
 * The exchange format "aryahub.quiz.v1" (docs/quiz-format.md): what a chatbot is asked to write and what "export JSON" gives.
 * Pure functions. The pasted text is only read here and is never stored or logged.
 *
 * Problems are returned as {question: int|null (1-based), code: string, value: string|null}; the Persian wording is in core/fa.js.
 */
final class QuizImport
{
    public const SCHEMA = 'aryahub.quiz.v1';
    public const MAX_BYTES = 100000;
    public const MAX_QUESTIONS = 50;
    public const TYPES = ['multiple_choice', 'true_false', 'fill_blank', 'matching', 'ordering', 'short_answer'];
    private const OPENERS = ['"', '“', '”', '„'];

    /** Reads a pasted answer: code fences, text around the JSON, smart quotes and trailing commas are forgiven. @return array{data: array<string, mixed>|null, error: string|null} */
    public static function parse(string $text): array
    {
        $fail = static fn(string $code): array => ['data' => null, 'error' => $code];
        if (strlen($text) > self::MAX_BYTES) { return $fail('TOO_LARGE'); }
        if (!mb_check_encoding($text, 'UTF-8')) { return $fail('JSON_INVALID'); }
        $text = str_replace("\u{FEFF}", '', $text);
        $from = strpos($text, '{');
        $to = strrpos($text, '}');
        if ($from === false || $to === false || $to < $from) { return $fail('JSON_NOT_FOUND'); }
        $json = substr($text, $from, $to - $from + 1);
        $data = json_decode($json, true, 32);
        if (!is_array($data)) { $data = json_decode(self::repair($json), true, 32); }
        if (!is_array($data) || array_is_list($data)) { return $fail('JSON_INVALID'); }
        return ['data' => $data, 'error' => null];
    }

    /** Rewrites common chatbot slips without touching the content of well-formed strings. */
    private static function repair(string $json): string
    {
        $chars = mb_str_split($json);
        $n = count($chars);
        $out = '';
        $open = null;   // the quote that opened the current string
        $nextVisible = static function (int $i) use ($chars, $n): string {
            while (++$i < $n) { if (trim($chars[$i]) !== '') { return $chars[$i]; } }
            return '';
        };
        for ($i = 0; $i < $n; $i++) {
            $c = $chars[$i];
            if ($open === null) {
                if (in_array($c, self::OPENERS, true)) { $open = $c; $out .= '"'; continue; }
                if ($c === ',' && in_array($nextVisible($i), ['}', ']'], true)) { continue; }   // trailing comma
                $out .= $c;
                continue;
            }
            if ($c === '\\' && $i + 1 < $n) { $out .= $c . $chars[++$i]; continue; }
            $closes = $open === '"' ? $c === '"' : (in_array($c, self::OPENERS, true) && in_array($nextVisible($i), [',', ':', ']', '}', ''], true));
            if ($closes) { $open = null; $out .= '"'; continue; }
            $out .= match ($c) { '"' => '\\"', "\n" => '\\n', "\r" => '', "\t" => '\\t', default => $c };
        }
        return $out;
    }

    /**
     * Checks a decoded quiz and rebuilds it from the known fields only (anything else a chatbot adds is dropped).
     * @param array<string, mixed> $in
     * @return array{quiz: array<string, mixed>|null, errors: list<array{question: int|null, code: string, value: string|null}>}
     */
    public static function check(array $in, int $maxQuestions = self::MAX_QUESTIONS): array
    {
        $errors = [];
        $err = static function (?int $q, string $code, ?string $value = null) use (&$errors): void { $errors[] = ['question' => $q, 'code' => $code, 'value' => $value === null ? null : mb_substr($value, 0, 80)]; };
        $str = static function (mixed $v, int $max): ?string {
            if (is_int($v) || is_float($v)) { $v = (string) $v; }
            if (!is_string($v)) { return null; }
            $v = trim($v);
            return $v === '' || mb_strlen($v) > $max ? null : $v;
        };
        $quiz = ['schema' => self::SCHEMA];
        if (isset($in['schema']) && $in['schema'] !== self::SCHEMA) { $err(null, 'SCHEMA'); }
        $title = $str($in['title'] ?? null, 200);
        if ($title === null) { $err(null, 'TITLE'); }
        $quiz['title'] = $title;
        $optional = static function (array $from, string $key, int $max, array &$to, ?int $q) use ($str, $err): void {
            $v = $from[$key] ?? null;
            if ($v === null || (is_string($v) && trim($v) === '')) { return; }
            $s = $str($v, $max);
            if ($s === null) { $err($q, 'TOO_LONG', $key); } else { $to[$key] = $s; }
        };
        $optional($in, 'description', 2000, $quiz, null);
        $optional($in, 'topic', 100, $quiz, null);
        if (!empty($in['language'])) {
            if (is_string($in['language']) && preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $in['language'])) { $quiz['language'] = $in['language']; } else { $err(null, 'LANGUAGE'); }
        }
        if (!empty($in['level'])) {
            if (in_array($in['level'], QuizSchema::DIFFICULTIES, true)) { $quiz['level'] = $in['level']; } else { $err(null, 'LEVEL'); }
        }
        $questions = $in['questions'] ?? null;
        if (!is_array($questions) || !array_is_list($questions) || $questions === []) { $err(null, 'QUESTIONS_MISSING'); return ['quiz' => null, 'errors' => $errors]; }
        if (count($questions) > $maxQuestions) { $err(null, 'TOO_MANY_QUESTIONS', (string) $maxQuestions); return ['quiz' => null, 'errors' => $errors]; }

        $quiz['questions'] = [];
        foreach ($questions as $i => $q) {
            $n = $i + 1;
            if (!is_array($q) || ($q !== [] && array_is_list($q))) { $err($n, 'QUESTION_OBJECT'); continue; }
            $type = $q['type'] ?? null;
            if (!in_array($type, self::TYPES, true)) { $err($n, 'TYPE', is_string($type) ? $type : null); continue; }
            $text = $str($q['text'] ?? null, 2000);
            if ($text === null) { $err($n, 'TEXT'); continue; }
            $out = ['type' => $type, 'text' => $text];
            $optional($q, 'explanation', 2000, $out, $n);
            $optional($q, 'hint', 500, $out, $n);
            $optional($q, 'topic', 100, $out, $n);
            if (!empty($q['level'])) {
                if (in_array($q['level'], QuizSchema::DIFFICULTIES, true)) { $out['level'] = $q['level']; } else { $err($n, 'LEVEL'); }
            }

            /** @return list<string>|null a list of distinct non-empty texts */
            $list = static function (mixed $v, int $min, int $max, int $len, string $badCode, string $dupCode) use ($str, $err, $n): ?array {
                if (!is_array($v) || !array_is_list($v) || count($v) < $min || count($v) > $max) { $err($n, $badCode); return null; }
                $seen = []; $clean = [];
                foreach ($v as $item) {
                    $s = $str($item, $len);
                    if ($s === null) { $err($n, $badCode); return null; }
                    $key = Scorer::normalizeText($s);
                    if (isset($seen[$key])) { $err($n, $dupCode, $s); return null; }
                    $seen[$key] = $s; $clean[] = $s;
                }
                return $clean;
            };

            if ($type === 'multiple_choice') {
                $options = $list($q['options'] ?? null, 2, 10, 500, 'OPTIONS', 'OPTION_DUPLICATE');
                $answer = $q['answer'] ?? null;
                if ($answer === null || $answer === [] || $answer === '') { $err($n, 'ANSWER_MISSING'); continue; }
                if ($options === null) { continue; }
                $byKey = [];
                foreach ($options as $o) { $byKey[Scorer::normalizeText($o)] = $o; }
                $picked = [];
                foreach (is_array($answer) ? $answer : [$answer] as $a) {
                    $s = $str($a, 500);
                    $match = $s === null ? null : ($byKey[Scorer::normalizeText($s)] ?? null);
                    if ($match === null) { $err($n, 'ANSWER_NOT_IN_OPTIONS', $s); continue 2; }
                    $picked[$match] = $match;
                }
                $out['options'] = $options;
                $out['answer'] = count($picked) === 1 ? (string) array_values($picked)[0] : array_values($picked);
            } elseif ($type === 'true_false') {
                $a = $q['answer'] ?? null;
                if (is_string($a)) { $a = match (mb_strtolower(trim($a))) { 'true', 'درست' => true, 'false', 'نادرست', 'غلط' => false, default => null }; }
                if (!is_bool($a)) { $err($n, 'ANSWER_BOOLEAN'); continue; }
                $out['answer'] = $a;
            } elseif ($type === 'fill_blank' || $type === 'short_answer') {
                if ($type === 'fill_blank' && !str_contains($text, '___')) { $err($n, 'BLANK_MISSING'); continue; }
                $answers = $list($q['answers'] ?? null, 1, 10, 200, 'ANSWERS', 'ANSWER_DUPLICATE');
                if ($answers === null) { continue; }
                $out['answers'] = $answers;
            } elseif ($type === 'matching') {
                $pairs = $q['pairs'] ?? null;
                if (!is_array($pairs) || !array_is_list($pairs) || count($pairs) < 2 || count($pairs) > 8) { $err($n, 'PAIRS'); continue; }
                $lefts = $list(array_map(static fn(mixed $p): mixed => is_array($p) ? ($p['left'] ?? null) : null, $pairs), 2, 8, 200, 'PAIRS', 'PAIR_DUPLICATE');
                $rights = $lefts === null ? null : $list(array_map(static fn(mixed $p): mixed => is_array($p) ? ($p['right'] ?? null) : null, $pairs), 2, 8, 200, 'PAIRS', 'PAIR_DUPLICATE');
                if ($rights === null) { continue; }
                $out['pairs'] = array_map(static fn(string $l, string $r): array => ['left' => $l, 'right' => $r], $lefts, $rights);
            } else {
                $items = $list($q['items'] ?? null, 2, 10, 200, 'ITEMS', 'ITEM_DUPLICATE');
                if ($items === null) { continue; }
                $out['items'] = $items;
            }
            $quiz['questions'][] = $out;
        }
        return ['quiz' => $errors === [] ? $quiz : null, 'errors' => $errors];
    }

    /** @param array<string, mixed> $quiz a result of check() @return array<string, mixed> internal definition (QuizSchema) */
    public static function toDefinition(array $quiz): array
    {
        $def = ['schema_version' => QuizSchema::VERSION, 'title' => $quiz['title'], 'description' => $quiz['description'] ?? ''];
        if (isset($quiz['level'])) { $def['difficulty'] = $quiz['level']; }
        foreach (['language', 'topic'] as $k) { if (isset($quiz[$k])) { $def[$k] = $quiz[$k]; } }
        $def['settings'] = ['shuffle_options' => true];
        $def['questions'] = array_map(static function (array $q): array {
            $d = ['type' => $q['type'], 'prompt' => $q['text']];
            foreach (['explanation', 'hint', 'topic'] as $k) { if (isset($q[$k])) { $d[$k] = $q[$k]; } }
            if (isset($q['level'])) { $d['difficulty'] = $q['level']; }
            if ($q['type'] === 'multiple_choice') {
                $correct = (array) $q['answer'];
                $d['type'] = count($correct) === 1 ? 'single_choice' : 'multiple_choice';
                $d['options'] = array_map(static fn(string $o): array => ['text' => $o, 'correct' => in_array($o, $correct, true)], $q['options']);
            } elseif ($q['type'] === 'true_false') {
                $d['correct_answer'] = $q['answer'];
            } elseif (isset($q['answers'])) {
                $d['accepted_answers'] = $q['answers'];
            } else {
                $d += array_intersect_key($q, ['pairs' => 1, 'items' => 1]);
            }
            return $d;
        }, $quiz['questions']);
        return $def;
    }

    /** @param array<string, mixed> $def a stored definition (QuizService::loadDefinition) @return array<string, mixed> */
    public static function fromDefinition(array $def): array
    {
        $out = ['schema' => self::SCHEMA, 'title' => $def['title']];
        if (($def['description'] ?? '') !== '') { $out['description'] = $def['description']; }
        foreach (['language', 'topic'] as $k) { if (!empty($def[$k])) { $out[$k] = $def[$k]; } }
        if (!empty($def['difficulty'])) { $out['level'] = $def['difficulty']; }
        $out['questions'] = array_map(static function (array $q): array {
            $o = ['type' => $q['type'], 'text' => $q['prompt']];
            switch ($q['type']) {
                case 'single_choice':
                case 'multiple_choice':
                    $correct = array_values(array_column(array_filter($q['options'], static fn(array $x): bool => $x['correct']), 'text'));
                    $o['type'] = 'multiple_choice';
                    $o['options'] = array_column($q['options'], 'text');
                    $o['answer'] = count($correct) === 1 ? $correct[0] : $correct;
                    break;
                case 'true_false': $o['answer'] = $q['correct_answer']; break;
                case 'short_answer':
                case 'fill_blank': $o['answers'] = $q['accepted_answers']; break;
                case 'matching': $o['pairs'] = $q['pairs']; break;
                default: $o['items'] = $q['items'];
            }
            foreach (['explanation', 'hint', 'topic'] as $k) { if (!empty($q[$k])) { $o[$k] = $q[$k]; } }
            if (!empty($q['difficulty'])) { $o['level'] = $q['difficulty']; }
            return $o;
        }, $def['questions']);
        return $out;
    }
}
