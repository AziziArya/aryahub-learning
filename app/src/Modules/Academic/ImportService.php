<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Core\Jalali;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Modules\Audit\AuditLog;
use AryaHub\Modules\Quiz\QuizImport;

/**
 * Bulk entry of academic content from a pasted table (CSV or cells copied from Excel) or JSON (format "aryahub.content.v1",
 * also what a chatbot is asked to write). The pasted text is read here and is never stored or logged.
 * A preview (dry run) and the real run go through the same checks. Problems are codes; the Persian wording is in core/fa.js.
 */
final class ImportService
{
    public const ENTITIES = ['subjects', 'topics', 'assignments', 'exams', 'resources'];
    public const MAX_BYTES = 200000;
    public const MAX_ROWS = 500;
    private const TYPES = ['pdf', 'presentation', 'document', 'image', 'link', 'text', 'other'];
    private const TYPE_WORDS = ['ارائه' => 'presentation', 'سند' => 'document', 'تصویر' => 'image', 'پیوند' => 'link', 'لینک' => 'link', 'متن' => 'text', 'دیگر' => 'other'];

    /** field => accepted column names; the first one is the heading of the sample file */
    public const COLUMNS = [
        'subjects' => ['name' => ['نام درس', 'درس', 'نام', 'name', 'title'], 'description' => ['توضیحات', 'توضیح', 'description']],
        'topics' => ['subject' => ['درس', 'نام درس', 'subject'], 'name' => ['نام موضوع', 'موضوع', 'نام', 'name', 'title'], 'description' => ['توضیحات', 'توضیح', 'description']],
        'assignments' => [
            'title' => ['عنوان', 'title'], 'subject' => ['درس', 'subject'], 'topic' => ['موضوع', 'topic'], 'dueDate' => ['تاریخ مهلت', 'مهلت', 'duedate', 'due', 'date'],
            'dueTime' => ['ساعت', 'ساعت مهلت', 'duetime', 'time'], 'description' => ['توضیحات', 'توضیح', 'description']],
        'exams' => [
            'title' => ['عنوان', 'title'], 'subject' => ['درس', 'subject'], 'topic' => ['موضوع', 'topic'], 'date' => ['تاریخ', 'تاریخ امتحان', 'date', 'examdate'],
            'time' => ['ساعت', 'time'], 'duration' => ['مدت دقیقه', 'مدت', 'duration', 'durationminutes'], 'description' => ['توضیحات', 'توضیح', 'description']],
        'resources' => [
            'title' => ['عنوان', 'title'], 'subject' => ['درس', 'subject'], 'topic' => ['موضوع', 'topic'], 'type' => ['نوع', 'type'],
            'url' => ['پیوند', 'لینک', 'url', 'link'], 'description' => ['توضیحات', 'توضیح', 'description']],
    ];

    private const SAMPLES = [
        'subjects' => ['ریاضی', ''],
        'topics' => ['ریاضی', 'کسرها', ''],
        'assignments' => ['تمرین صفحهٔ ۲۰', 'ریاضی', '', '1405/09/25', '23:59', ''],
        'exams' => ['امتحان نوبت اول', 'ریاضی', '', '1405/10/10', '08:00', '60', ''],
        'resources' => ['فیلم آموزشی کسرها', 'ریاضی', '', 'پیوند', 'https://example.com/video', ''],
    ];

    public function __construct(private readonly Database $db, private readonly AuditLog $audit) {}

    /** A sample table with Persian headings, with a byte order mark so Excel reads it as UTF-8. */
    public static function template(string $entity): string
    {
        $line = static fn(array $cells): string => implode(',', array_map(static fn(string $c): string => preg_match('/[",\n]/', $c) ? '"' . str_replace('"', '""', $c) . '"' : $c, $cells)) . "\r\n";
        return "\u{FEFF}" . $line(array_map(static fn(array $a): string => $a[0], array_values(self::COLUMNS[$entity]))) . $line(self::SAMPLES[$entity]);
    }

    private static function key(string $s): string
    {
        $s = strtr(mb_strtolower(trim($s)), ['ي' => 'ی', 'ك' => 'ک', "\u{200C}" => '', '_' => '', '(' => '', ')' => '', "\u{FEFF}" => '']);
        return (string) preg_replace('/\s+/u', ' ', trim($s));
    }

    private static function fail(string $code): HttpException { return new HttpException(422, $code, 'The pasted text could not be read.'); }

    /**
     * @return array{rows: list<array{entity: string, row: int, data: array<string, string>}>, ignored: list<string>}
     */
    public static function parse(string $text, ?string $entity): array
    {
        if (strlen($text) > self::MAX_BYTES) { throw self::fail('IMPORT_TOO_LARGE'); }
        if (!mb_check_encoding($text, 'UTF-8')) { throw self::fail('IMPORT_UNREADABLE'); }
        $text = trim(str_replace("\u{FEFF}", '', $text));
        $json = preg_match('/^(?:```[a-z]*\s*)?[\[{]/i', $text) === 1 || preg_match('/```(?:json)?\s*[\[{]/i', $text) === 1;
        $out = $json ? self::fromJson($text, $entity) : self::fromTable($text, $entity);
        if ($out['rows'] === []) { throw self::fail('IMPORT_EMPTY'); }
        if (count($out['rows']) > self::MAX_ROWS) { throw self::fail('IMPORT_TOO_MANY'); }
        return $out;
    }

    private static function fromJson(string $text, ?string $entity): array
    {
        $object = strpos($text, '{');
        $list = strpos($text, '[');
        if ($list !== false && ($object === false || $list < $object)) {   // a bare list
            $end = strrpos($text, ']');
            $text = '{"items":' . substr($text, $list, $end === false ? null : $end - $list + 1) . '}';
        }
        $parsed = QuizImport::parse($text);
        if ($parsed['data'] === null) { throw self::fail('IMPORT_UNREADABLE'); }
        $sections = [];
        foreach ($parsed['data'] as $k => $v) {
            if (!is_array($v)) { continue; }
            if (in_array($k, self::ENTITIES, true)) { $sections[$k] = $v; }
            if ($k === 'items') {
                if ($entity === null) { throw self::fail('IMPORT_NEEDS_KIND'); }
                $sections[$entity] = array_merge($sections[$entity] ?? [], $v);
            }
        }
        $rows = [];
        $ignored = [];
        foreach (self::ENTITIES as $e) {   // subjects first, so later rows can name them
            $n = 0;
            foreach ($sections[$e] ?? [] as $item) {
                $data = [];
                foreach (is_array($item) ? $item : [] as $name => $value) {
                    $field = self::field($e, (string) $name);
                    if ($field === null) { $ignored[(string) $name] = true; continue; }
                    $data[$field] = is_scalar($value) ? trim((string) $value) : '';
                }
                $rows[] = ['entity' => $e, 'row' => ++$n, 'data' => $data];
            }
        }
        return ['rows' => $rows, 'ignored' => array_keys($ignored)];
    }

    private static function field(string $entity, string $name): ?string
    {
        $key = self::key($name);
        foreach (self::COLUMNS[$entity] as $field => $aliases) {
            if ($key === self::key($field)) { return $field; }
        }
        foreach (self::COLUMNS[$entity] as $field => $aliases) {
            foreach ($aliases as $a) { if ($key === self::key($a)) { return $field; } }
        }
        return null;
    }

    private static function fromTable(string $text, ?string $entity): array
    {
        if ($entity === null) { throw self::fail('IMPORT_NEEDS_KIND'); }
        $first = strtok($text, "\n") ?: '';
        $delimiter = str_contains($first, "\t") ? "\t" : (substr_count($first, ';') > substr_count($first, ',') ? ';' : ',');
        $h = fopen('php://temp', 'w+b');
        fwrite($h, $text);
        rewind($h);
        $header = fgetcsv($h, null, $delimiter, '"', '') ?: [];
        $map = [];
        $ignored = [];
        foreach ($header as $i => $name) {
            $field = self::field($entity, (string) $name);
            if ($field === null || in_array($field, $map, true)) { if (trim((string) $name) !== '') { $ignored[] = trim((string) $name); } continue; }
            $map[$i] = $field;
        }
        if ($map === []) { throw self::fail('IMPORT_NO_HEADER'); }
        $rows = [];
        $n = 0;
        while (($cells = fgetcsv($h, null, $delimiter, '"', '')) !== false) {
            $n++;
            if (trim(implode('', array_map('strval', $cells))) === '') { continue; }
            $data = [];
            foreach ($map as $i => $field) { $data[$field] = trim((string) ($cells[$i] ?? '')); }
            $rows[] = ['entity' => $entity, 'row' => $n, 'data' => $data];
            if (count($rows) > self::MAX_ROWS) { break; }
        }
        fclose($h);
        return ['rows' => $rows, 'ignored' => $ignored];
    }

    /** @return array<string, mixed> */
    public function run(Principal $actor, ?string $entity, string $text, string $status, bool $onlyValid, bool $dryRun): array
    {
        ['rows' => $rows, 'ignored' => $ignored] = self::parse($text, $entity);
        $subjects = [];
        foreach ($this->db->all('SELECT id, name FROM subjects') as $r) { $subjects[self::key($r['name'])] = $r['id']; }
        $topics = [];
        foreach ($this->db->all('SELECT id, subject_id, name FROM topics') as $r) { $topics[$r['subject_id'] . '|' . self::key($r['name'])] = $r['id']; }
        $seen = $this->existing();

        $report = [];
        $inserts = [];
        $now = Clock::db();
        foreach ($rows as $row) {
            $e = $row['entity'];
            $d = $row['data'];
            $errors = [];
            $err = static function (string $field, string $code) use (&$errors, $d): void { $errors[] = ['field' => $field, 'code' => $code, 'value' => mb_substr($d[$field] ?? '', 0, 60)]; };
            $text = static function (string $field, int $max, bool $required) use ($d, $err): ?string {
                $v = $d[$field] ?? '';
                if ($v === '') { if ($required) { $err($field, 'REQUIRED'); } return null; }
                if (mb_strlen($v) > $max) { $err($field, 'TOO_LONG'); }
                return $v;
            };
            $titleField = in_array($e, ['subjects', 'topics'], true) ? 'name' : 'title';
            $name = $text($titleField, $titleField === 'name' ? 150 : 200, true);
            $cols = [$titleField => $name, 'description' => $text('description', $e === 'resources' ? 20000 : ($titleField === 'name' ? 2000 : 10000), false)];
            $date = null;

            $subjectId = null;
            if ($e !== 'subjects') {
                $sname = $d['subject'] ?? '';
                if ($sname !== '') { $subjectId = $subjects[self::key($sname)] ?? null; if ($subjectId === null) { $err('subject', 'SUBJECT_UNKNOWN'); } }
                elseif ($e === 'topics') { $err('subject', 'REQUIRED'); }
                $cols['subject_id'] = $subjectId;
            }
            if (!in_array($e, ['subjects', 'topics'], true)) {
                $tname = $d['topic'] ?? '';
                $cols['topic_id'] = null;
                if ($tname !== '') {
                    $cols['topic_id'] = $subjectId === null ? null : ($topics[$subjectId . '|' . self::key($tname)] ?? null);
                    if ($cols['topic_id'] === null) { $err('topic', 'TOPIC_UNKNOWN'); }
                }
                $cols['status'] = $status;
            }
            if ($e === 'assignments') {
                if (($d['dueDate'] ?? '') !== '') {
                    $date = Jalali::tehranToDb($d['dueDate'], $d['dueTime'] ?? '', '23:59');
                    if ($date === null) { $err('dueDate', 'BAD_DATE'); }
                }
                $cols['due_at'] = $date;
                $cols['assigned_at'] = $status === 'published' ? $now : null;
            }
            if ($e === 'exams') {
                if (($d['date'] ?? '') === '') { $err('date', 'REQUIRED'); }
                else { $date = Jalali::tehranToDb($d['date'], $d['time'] ?? '', '08:00'); if ($date === null) { $err('date', 'BAD_DATE'); } }
                $cols['exam_at'] = $date;
                $minutes = Jalali::latinDigits($d['duration'] ?? '');
                if ($minutes !== '' && (!ctype_digit($minutes) || (int) $minutes < 1 || (int) $minutes > 1440)) { $err('duration', 'BAD_NUMBER'); }
                $cols['duration_minutes'] = $minutes === '' ? null : (int) $minutes;
            }
            if ($e === 'resources') {
                $url = $text('url', 2048, false);
                if ($url !== null && (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true))) { $err('url', 'BAD_URL'); }
                $word = self::key($d['type'] ?? '');
                $type = $word === '' ? ($url !== null ? 'link' : 'text') : (self::TYPE_WORDS[$word] ?? $word);
                if (!in_array($type, self::TYPES, true)) { $err('type', 'BAD_TYPE'); }
                elseif ($type !== 'text' && $url === null) { $err('url', 'URL_REQUIRED'); }
                $cols['resource_type'] = $type;
                $cols['external_url'] = $url;
            }

            $duplicate = false;
            if ($errors === []) {
                $dupe = self::dupeKey($e, (string) $name, $subjectId, $date);
                $duplicate = isset($seen[$dupe]);
                if (!$duplicate) {
                    $seen[$dupe] = true;
                    $id = Ids::uuidv7();
                    $inserts[] = [$e, ['id' => $id] + $cols];
                    if ($e === 'subjects') { $subjects[self::key((string) $name)] = $id; }
                    if ($e === 'topics') { $topics[$subjectId . '|' . self::key((string) $name)] = $id; }
                }
            }
            $report[] = ['entity' => $e, 'row' => $row['row'], 'title' => mb_substr((string) $name, 0, 200), 'date' => Clock::iso($date), 'errors' => $errors, 'duplicate' => $duplicate];
        }

        $invalid = count(array_filter($report, static fn(array $r): bool => $r['errors'] !== []));
        $counts = ['total' => count($report), 'ready' => count($inserts), 'invalid' => $invalid, 'duplicate' => count(array_filter($report, static fn(array $r): bool => $r['duplicate'])), 'created' => 0];
        if (!$dryRun) {
            if ($invalid > 0 && !$onlyValid) { throw new HttpException(422, 'IMPORT_HAS_ERRORS', 'Some rows have problems. Fix them or import only the good rows.'); }
            $this->db->transaction(function () use ($inserts, $actor, $now): void {
                foreach ($inserts as [$e, $cols]) {
                    $cols += ['created_at' => $now, 'updated_at' => $now];
                    if (!in_array($e, ['subjects', 'topics'], true)) { $cols['created_by'] = $actor->userId; }
                    $names = array_keys($cols);
                    $this->db->exec('INSERT INTO ' . $e . ' (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')', array_values($cols));
                    $this->audit->audit($actor->userId, $e . '.created', rtrim($e, 's'), $cols['id'], ['via' => 'import']);
                }
            });
            $counts['created'] = count($inserts);
        }
        return ['rows' => $report, 'counts' => $counts, 'ignored' => array_slice($ignored, 0, 20)];
    }

    /** "Same item": a subject or topic by name; an assignment or exam by title and Tehran day; a resource by title and subject. */
    private static function dupeKey(string $entity, string $name, ?string $subjectId, ?string $date): string
    {
        $extra = match ($entity) {
            'topics', 'resources' => (string) $subjectId,
            'assignments', 'exams' => $date === null ? '' : (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d'),
            default => '',
        };
        return $entity . '|' . self::key($name) . '|' . $extra;
    }

    /** @return array<string, true> */
    private function existing(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT name FROM subjects') as $r) { $out[self::dupeKey('subjects', $r['name'], null, null)] = true; }
        foreach ($this->db->all('SELECT subject_id, name FROM topics') as $r) { $out[self::dupeKey('topics', $r['name'], $r['subject_id'], null)] = true; }
        foreach ($this->db->all("SELECT title, due_at FROM assignments WHERE status <> 'archived'") as $r) { $out[self::dupeKey('assignments', $r['title'], null, $r['due_at'])] = true; }
        foreach ($this->db->all("SELECT title, exam_at FROM exams WHERE status <> 'archived'") as $r) { $out[self::dupeKey('exams', $r['title'], null, $r['exam_at'])] = true; }
        foreach ($this->db->all("SELECT title, subject_id FROM resources WHERE status <> 'archived'") as $r) { $out[self::dupeKey('resources', $r['title'], $r['subject_id'], null)] = true; }
        return $out;
    }
}
