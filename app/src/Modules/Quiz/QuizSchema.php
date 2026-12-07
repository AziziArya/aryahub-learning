<?php
declare(strict_types=1);

namespace AryaHub\Modules\Quiz;

/**
 * Quiz definition format v1 (JSON). Pure functions, no database. Used for admin import, community authoring and (later) AI output:
 * nothing becomes a quiz without passing validate(). Unknown fields are errors, never silently dropped or repaired.
 *
 * {
 *   "schema_version": 1, "title": "...", "description": "...", "difficulty": "easy|medium|hard", "estimated_duration_minutes": 10,
 *   "settings": { "time_limit_seconds": null|int, "shuffle_questions": bool, "shuffle_options": bool,
 *                 "show_answers_after_submit": bool, "max_attempts": null|int, "passing_percentage": null|0..100 },
 *   "questions": [
 *     { "id": "q1", "type": "single_choice|multiple_choice", "prompt": "...", "explanation": "...", "points": 1,
 *       "options": [ {"text": "...", "correct": true}, ... ] },
 *     { "type": "true_false", "prompt": "...", "correct_answer": true },
 *     { "type": "short_answer", "prompt": "...", "accepted_answers": ["..."], "case_sensitive": false },
 *     { "type": "fill_blank", "prompt": "... ___ ...", "accepted_answers": ["..."] },
 *     { "type": "matching", "prompt": "...", "pairs": [ {"left": "...", "right": "..."}, ... ] },
 *     { "type": "ordering", "prompt": "...", "items": ["first", "second", ...] }   (listed in the correct order)
 *   ]
 * }
 */
final class QuizSchema
{
    public const VERSION = 1;
    public const TYPES = ['single_choice', 'multiple_choice', 'true_false', 'short_answer', 'fill_blank', 'matching', 'ordering'];
    /** Types answered by typing: their stored "options" are the accepted answers and are never shown before submission. */
    public const TEXT_TYPES = ['short_answer', 'fill_blank'];
    public const DIFFICULTIES = ['easy', 'medium', 'hard'];
    public const MAX_QUESTIONS = 200;

    private const TOP = ['schema_version', 'title', 'description', 'difficulty', 'estimated_duration_minutes', 'language', 'topic', 'settings', 'questions'];
    private const SETTINGS = ['time_limit_seconds', 'shuffle_questions', 'shuffle_options', 'show_answers_after_submit', 'max_attempts', 'passing_percentage'];
    private const QUESTION = ['id', 'type', 'prompt', 'explanation', 'points', 'difficulty', 'options', 'correct_answer', 'accepted_answers', 'case_sensitive', 'hint', 'topic', 'pairs', 'items'];

    /** @return list<array{path: string, message: string}> empty = valid */
    public static function validate(mixed $def): array
    {
        $i = [];
        $err = static function (string $path, string $msg) use (&$i): void { $i[] = ['path' => $path, 'message' => $msg]; };
        if (!is_array($def) || ($def !== [] && array_is_list($def))) {
            return [['path' => '', 'message' => 'The quiz must be a JSON object.']];
        }
        foreach (array_keys($def) as $k) { if (!in_array($k, self::TOP, true)) { $err((string) $k, 'Unknown field.'); } }
        if (isset($def['schema_version']) && $def['schema_version'] !== self::VERSION) { $err('schema_version', 'Unsupported schema_version (expected ' . self::VERSION . ').'); }
        self::str($def, 'title', '', true, 1, 200, $err);
        self::str($def, 'description', '', false, 0, 2000, $err);
        self::str($def, 'topic', '', false, 0, 100, $err);
        if (isset($def['language']) && (!is_string($def['language']) || !preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $def['language']))) { $err('language', 'Use a language code such as fa or en.'); }
        if (isset($def['difficulty']) && !in_array($def['difficulty'], self::DIFFICULTIES, true)) { $err('difficulty', 'Must be easy, medium or hard.'); }
        if (isset($def['estimated_duration_minutes']) && (!is_int($def['estimated_duration_minutes']) || $def['estimated_duration_minutes'] < 1 || $def['estimated_duration_minutes'] > 600)) { $err('estimated_duration_minutes', 'Must be a whole number from 1 to 600.'); }

        if (isset($def['settings'])) {
            $s = $def['settings'];
            if (!is_array($s) || ($s !== [] && array_is_list($s))) {
                $err('settings', 'Must be an object.');
            } else {
                foreach (array_keys($s) as $k) { if (!in_array($k, self::SETTINGS, true)) { $err("settings.$k", 'Unknown setting.'); } }
                self::intOrNull($s, 'time_limit_seconds', 10, 14400, $err);
                self::intOrNull($s, 'max_attempts', 1, 100, $err);
                self::intOrNull($s, 'passing_percentage', 0, 100, $err);
                foreach (['shuffle_questions', 'shuffle_options', 'show_answers_after_submit'] as $b) { if (isset($s[$b]) && !is_bool($s[$b])) { $err("settings.$b", 'Must be true or false.'); } }
            }
        }

        $qs = $def['questions'] ?? null;
        if (!is_array($qs) || !array_is_list($qs) || $qs === []) {
            $err('questions', 'Add at least one question (a list).');
            return $i;
        }
        if (count($qs) > self::MAX_QUESTIONS) { $err('questions', 'At most ' . self::MAX_QUESTIONS . ' questions.'); }
        $ids = [];
        foreach ($qs as $n => $q) {
            $p = "questions[$n]";
            if (!is_array($q) || ($q !== [] && array_is_list($q))) { $err($p, 'Each question must be an object.'); continue; }
            foreach (array_keys($q) as $k) { if (!in_array($k, self::QUESTION, true)) { $err("$p.$k", 'Unknown field.'); } }
            if (isset($q['id'])) {
                if (!is_string($q['id']) || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $q['id'])) { $err("$p.id", 'Use 1-40 letters, digits, - or _.'); }
                elseif (isset($ids[$q['id']])) { $err("$p.id", "Duplicate id '{$q['id']}'."); }
                else { $ids[$q['id']] = true; }
            }
            self::str($q, 'prompt', $p . '.', true, 1, 2000, $err);
            self::str($q, 'explanation', $p . '.', false, 0, 2000, $err);
            self::str($q, 'hint', $p . '.', false, 0, 500, $err);
            self::str($q, 'topic', $p . '.', false, 0, 100, $err);
            if (isset($q['points']) && (!is_int($q['points']) || $q['points'] < 1 || $q['points'] > 100)) { $err("$p.points", 'Must be a whole number from 1 to 100.'); }
            if (isset($q['difficulty']) && !in_array($q['difficulty'], self::DIFFICULTIES, true)) { $err("$p.difficulty", 'Must be easy, medium or hard.'); }
            $type = $q['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::TYPES, true)) { $err("$p.type", 'Must be one of: ' . implode(', ', self::TYPES) . '.'); continue; }
            self::byType($q, $type, $p, $err);
        }
        return $i;
    }

    /** @param callable(string, string): void $err */
    private static function byType(array $q, string $type, string $p, callable $err): void
    {
        $forbid = static function (array $names) use ($q, $p, $type, $err): void {
            foreach ($names as $f) { if (array_key_exists($f, $q)) { $err("$p.$f", "Not allowed for $type questions."); } }
        };
        if ($type === 'matching' || $type === 'ordering') {
            $forbid(['options', 'correct_answer', 'accepted_answers', 'case_sensitive', $type === 'matching' ? 'items' : 'pairs']);
            self::sequence($q, $type, $p, $err);
            return;
        }
        $forbid(['pairs', 'items']);
        if ($type === 'true_false') {
            $forbid(['options', 'accepted_answers', 'case_sensitive']);
            if (!array_key_exists('correct_answer', $q) || !is_bool($q['correct_answer'])) { $err("$p.correct_answer", 'Required: true or false.'); }
            return;
        }
        if (in_array($type, self::TEXT_TYPES, true)) {
            $forbid(['options', 'correct_answer']);
            if ($type === 'fill_blank' && is_string($q['prompt'] ?? null) && !str_contains($q['prompt'], '___')) { $err("$p.prompt", 'Mark the blank with three underscores (___).'); }
            $a = $q['accepted_answers'] ?? null;
            if (!is_array($a) || !array_is_list($a) || $a === [] || count($a) > 10) { $err("$p.accepted_answers", 'Give 1 to 10 accepted answers.'); }
            else {
                $seen = [];
                foreach ($a as $k => $v) {
                    if (!is_string($v) || trim($v) === '' || mb_strlen($v) > 200) { $err("$p.accepted_answers[$k]", 'Must be non-empty text up to 200 characters.'); continue; }
                    $norm = Scorer::normalizeText($v, !empty($q['case_sensitive']));
                    if (isset($seen[$norm])) { $err("$p.accepted_answers[$k]", 'Duplicate answer.'); }
                    $seen[$norm] = true;
                }
            }
            if (isset($q['case_sensitive']) && !is_bool($q['case_sensitive'])) { $err("$p.case_sensitive", 'Must be true or false.'); }
            return;
        }
        $forbid(['correct_answer', 'accepted_answers', 'case_sensitive']);
        $o = $q['options'] ?? null;
        if (!is_array($o) || !array_is_list($o) || count($o) < 2 || count($o) > 10) { $err("$p.options", 'Give 2 to 10 options.'); return; }
        $correct = 0;
        $seen = [];
        foreach ($o as $k => $opt) {
            $op = "$p.options[$k]";
            if (!is_array($opt) || ($opt !== [] && array_is_list($opt))) { $err($op, 'Each option must be an object.'); continue; }
            foreach (array_keys($opt) as $f) { if (!in_array($f, ['text', 'correct'], true)) { $err("$op.$f", 'Unknown field.'); } }
            if (!isset($opt['text']) || !is_string($opt['text']) || trim($opt['text']) === '' || mb_strlen($opt['text']) > 500) { $err("$op.text", 'Required text up to 500 characters.'); }
            else {
                $norm = mb_strtolower(trim($opt['text']));
                if (isset($seen[$norm])) { $err("$op.text", 'Duplicate option text.'); }
                $seen[$norm] = true;
            }
            if (isset($opt['correct']) && !is_bool($opt['correct'])) { $err("$op.correct", 'Must be true or false.'); }
            if (($opt['correct'] ?? false) === true) { $correct++; }
        }
        if ($type === 'single_choice' && $correct !== 1) { $err("$p.options", 'A single_choice question needs exactly one correct option.'); }
        if ($type === 'multiple_choice' && $correct < 1) { $err("$p.options", 'A multiple_choice question needs at least one correct option.'); }
    }

    /** @param callable(string, string): void $err */
    private static function sequence(array $q, string $type, string $p, callable $err): void
    {
        $matching = $type === 'matching';
        $field = $matching ? 'pairs' : 'items';
        $max = $matching ? 8 : 10;
        $list = $q[$field] ?? null;
        if (!is_array($list) || !array_is_list($list) || count($list) < 2 || count($list) > $max) { $err("$p.$field", "Give 2 to $max $field."); return; }
        $seen = [];
        foreach ($list as $k => $item) {
            if ($matching && (!is_array($item) || array_diff(array_keys($item), ['left', 'right']) !== [])) { $err("$p.pairs[$k]", 'Use {"left": ..., "right": ...}.'); continue; }
            foreach ($matching ? ['left' => $item['left'] ?? null, 'right' => $item['right'] ?? null] : ['item' => $item] as $side => $v) {
                if (!is_string($v) || trim($v) === '' || mb_strlen($v) > 200) { $err("$p.{$field}[$k]", 'Required text up to 200 characters.'); continue; }
                $norm = $side . ':' . Scorer::normalizeText($v);
                if (isset($seen[$norm])) { $err("$p.{$field}[$k]", 'Duplicate entry.'); }
                $seen[$norm] = true;
            }
        }
    }

    /** @param callable(string, string): void $err */
    private static function str(array $a, string $k, string $prefix, bool $req, int $min, int $max, callable $err): void
    {
        if (!isset($a[$k])) { if ($req) { $err($prefix . $k, 'Required.'); } return; }
        if (!is_string($a[$k])) { $err($prefix . $k, 'Must be text.'); return; }
        $len = mb_strlen(trim($a[$k]));
        if ($len < $min || $len > $max) { $err($prefix . $k, $min > 0 ? "Use $min to $max characters." : "Use at most $max characters."); }
    }

    /** @param callable(string, string): void $err */
    private static function intOrNull(array $s, string $k, int $min, int $max, callable $err): void
    {
        if (array_key_exists($k, $s) && $s[$k] !== null && (!is_int($s[$k]) || $s[$k] < $min || $s[$k] > $max)) { $err("settings.$k", "Must be null or a whole number from $min to $max."); }
    }

    /** Canonical form with defaults filled in. Call only after validate() returned no issues. @return array<string, mixed> */
    public static function normalize(array $d): array
    {
        $s = $d['settings'] ?? [];
        $out = [
            'schema_version' => self::VERSION,
            'title' => trim($d['title']),
            'description' => isset($d['description']) ? trim($d['description']) : '',
            'difficulty' => $d['difficulty'] ?? null,
            'estimated_duration_minutes' => $d['estimated_duration_minutes'] ?? null,
            'settings' => [
                'time_limit_seconds' => $s['time_limit_seconds'] ?? null,
                'shuffle_questions' => $s['shuffle_questions'] ?? false,
                'shuffle_options' => $s['shuffle_options'] ?? false,
                'show_answers_after_submit' => $s['show_answers_after_submit'] ?? true,
                'max_attempts' => $s['max_attempts'] ?? null,
                'passing_percentage' => $s['passing_percentage'] ?? null,
            ],
            'questions' => [],
        ];
        foreach (['language', 'topic'] as $k) { if (isset($d[$k]) && trim($d[$k]) !== '') { $out[$k] = trim($d[$k]); } }
        foreach ($d['questions'] as $n => $q) {
            $nq = ['id' => $q['id'] ?? 'q' . ($n + 1), 'type' => $q['type'], 'prompt' => trim($q['prompt']), 'explanation' => isset($q['explanation']) ? trim($q['explanation']) : '', 'points' => $q['points'] ?? 1, 'difficulty' => $q['difficulty'] ?? null];
            if ($q['type'] === 'true_false') { $nq['correct_answer'] = $q['correct_answer']; }
            elseif (in_array($q['type'], self::TEXT_TYPES, true)) { $nq['accepted_answers'] = array_map('trim', $q['accepted_answers']); $nq['case_sensitive'] = $q['case_sensitive'] ?? false; }
            elseif ($q['type'] === 'matching') { $nq['pairs'] = array_map(static fn(array $x): array => ['left' => trim($x['left']), 'right' => trim($x['right'])], $q['pairs']); }
            elseif ($q['type'] === 'ordering') { $nq['items'] = array_map('trim', $q['items']); }
            else { $nq['options'] = array_map(static fn(array $o): array => ['text' => trim($o['text']), 'correct' => $o['correct'] ?? false], $q['options']); }
            foreach (['hint', 'topic'] as $k) { if (isset($q[$k]) && trim($q[$k]) !== '') { $nq[$k] = trim($q[$k]); } }
            $out['questions'][] = $nq;
        }
        // Auto ids must not collide with explicit ones.
        $seen = [];
        foreach ($out['questions'] as $n => &$q) {
            if (isset($seen[$q['id']])) { $q['id'] = 'q' . ($n + 1) . '_' . substr(bin2hex(random_bytes(2)), 0, 4); }
            $seen[$q['id']] = true;
        }
        return $out;
    }
}
