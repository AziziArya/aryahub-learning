<?php
declare(strict_types=1);

namespace AryaHub\Http;

use AryaHub\Core\Ids;

/**
 * Declarative request validation. Unknown fields are REJECTED, not ignored, so a client can never smuggle in
 * `role`, `xp`, `score` or `owner` (mass assignment).
 *
 * Rule keys: type(string|int|bool|any) required nullable trim lower min max email regex enum uuid timezone message
 *
 * Absent vs null: an ABSENT field is skipped ("leave unchanged"). An explicit null is also skipped unless the rule says
 * `nullable => true`, in which case it is returned as null ("clear this value"). `required` always wins over `nullable`.
 */
final class Validator
{
    /** @param array<string, array<string, mixed>> $rules @return array<string, mixed> */
    public static function validate(mixed $data, array $rules): array
    {
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw HttpException::validation([['field' => '', 'message' => 'Send a JSON object.']]);
        }
        $issues = [];
        foreach (array_keys($data) as $k) {
            if (!array_key_exists((string) $k, $rules)) {
                $issues[] = ['field' => (string) $k, 'message' => 'Unknown field.'];
            }
        }
        $out = [];
        foreach ($rules as $field => $r) {
            $present = array_key_exists($field, $data) && $data[$field] !== null;
            if (!$present) {
                if ($r['required'] ?? false) { $issues[] = ['field' => $field, 'message' => 'Required.']; }
                elseif (($r['nullable'] ?? false) && array_key_exists($field, $data)) { $out[$field] = null; }   // explicit null = clear
                continue;
            }
            $v = $data[$field];
            $type = $r['type'] ?? 'string';
            if ($type === 'string') {
                if (!is_string($v)) { $issues[] = ['field' => $field, 'message' => 'Must be text.']; continue; }
                if ($r['trim'] ?? false) { $v = trim($v); }
                if ($r['lower'] ?? false) { $v = mb_strtolower($v); }
                $len = mb_strlen($v);
                if (isset($r['min']) && $len < $r['min']) { $issues[] = ['field' => $field, 'message' => $r['min_message'] ?? "Use at least {$r['min']} characters."]; continue; }
                if (isset($r['max']) && $len > $r['max']) { $issues[] = ['field' => $field, 'message' => $r['max_message'] ?? "Use at most {$r['max']} characters."]; continue; }
                if (($r['email'] ?? false) && !filter_var($v, FILTER_VALIDATE_EMAIL)) { $issues[] = ['field' => $field, 'message' => 'Enter a valid email address.']; continue; }
                if (isset($r['regex']) && !preg_match($r['regex'], $v)) { $issues[] = ['field' => $field, 'message' => $r['message'] ?? 'Invalid format.']; continue; }
                if (isset($r['enum']) && !in_array($v, $r['enum'], true)) { $issues[] = ['field' => $field, 'message' => 'Not an allowed value.']; continue; }
                if (($r['uuid'] ?? false) && !Ids::isUuid($v)) { $issues[] = ['field' => $field, 'message' => 'Invalid id.']; continue; }
                if (($r['timezone'] ?? false) && !in_array($v, \DateTimeZone::listIdentifiers(), true) && $v !== 'UTC') { $issues[] = ['field' => $field, 'message' => 'Unknown timezone.']; continue; }
            } elseif ($type === 'int') {
                if (!is_int($v)) { $issues[] = ['field' => $field, 'message' => 'Must be a whole number.']; continue; }
                if (isset($r['min']) && $v < $r['min']) { $issues[] = ['field' => $field, 'message' => "Must be at least {$r['min']}."]; continue; }
                if (isset($r['max']) && $v > $r['max']) { $issues[] = ['field' => $field, 'message' => "Must be at most {$r['max']}."]; continue; }
            } elseif ($type === 'any') {
                // caller validates the structure itself (e.g. QuizSchema for quiz definitions)
            } elseif ($type === 'bool') {
                if (!is_bool($v)) { $issues[] = ['field' => $field, 'message' => 'Must be true or false.']; continue; }
            }
            $out[$field] = $v;
        }
        if ($issues !== []) {
            throw HttpException::validation($issues);
        }
        return $out;
    }

    /** Query-string variant: values arrive as strings. @param array<string, string> $q @param array<string, array<string, mixed>> $rules @return array<string, mixed> */
    public static function query(array $q, array $rules): array
    {
        $typed = [];
        foreach ($q as $k => $v) {
            $typed[$k] = (($rules[$k]['type'] ?? 'string') === 'int' && preg_match('/^-?\d+$/', (string) $v)) ? (int) $v : $v;
        }
        return self::validate($typed === [] ? [] : $typed, $rules);
    }
}
