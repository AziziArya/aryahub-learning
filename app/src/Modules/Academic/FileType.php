<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

/**
 * The allow list of uploadable files. The extension picks the rule and the CONTENT has to satisfy it; the browser's
 * declared type is never read. SVG, HTML, archives and macro-enabled Office files are not accepted.
 */
final class FileType
{
    private const MIME = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'txt' => 'text/plain',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];
    private const OFFICE_FOLDER = ['docx' => 'word/', 'pptx' => 'ppt/', 'xlsx' => 'xl/'];

    /** @return list<string> */
    public static function extensions(): array { return array_keys(self::MIME); }

    /** @return array{extension: string, mime: string}|null null when the name or the content is not allowed */
    public static function detect(string $name, string $path): ?array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::MIME[$ext])) { return null; }
        $head = (string) file_get_contents($path, false, null, 0, 16);
        $ok = match ($ext) {
            'pdf' => str_starts_with($head, '%PDF-'),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1a\n") && self::imageType($path) === IMAGETYPE_PNG,
            'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF") && self::imageType($path) === IMAGETYPE_JPEG,
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'txt' => self::isText($path),
            default => self::isOffice($path, self::OFFICE_FOLDER[$ext]),
        };
        return $ok ? ['extension' => $ext, 'mime' => self::MIME[$ext]] : null;
    }

    private static function imageType(string $path): int
    {
        $info = @getimagesize($path);
        return $info === false ? 0 : $info[2];
    }

    private static function isText(string $path): bool
    {
        $text = (string) file_get_contents($path);
        return !str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8');
    }

    private static function isOffice(string $path, string $folder): bool
    {
        $names = self::zipNames($path);
        if ($names === null || !in_array('[Content_Types].xml', $names, true)) { return false; }
        $inFolder = false;
        foreach ($names as $n) {
            if (str_ends_with(strtolower($n), 'vbaproject.bin')) { return false; }   // macros
            $inFolder = $inFolder || str_starts_with($n, $folder);
        }
        return $inFolder;
    }

    /** Entry names from the ZIP central directory (no extraction, no ext-zip needed). @return list<string>|null */
    private static function zipNames(string $path): ?array
    {
        $size = (int) filesize($path);
        if ($size < 22 || (string) file_get_contents($path, false, null, 0, 4) !== "PK\x03\x04") { return null; }
        $tail = (string) file_get_contents($path, false, null, max(0, $size - 65557));
        $at = strrpos($tail, "PK\x05\x06");
        if ($at === false || strlen($tail) - $at < 22) { return null; }
        $end = unpack('vtotal/Vsize/Voffset', substr($tail, $at + 10, 10));
        if ($end['size'] < 1 || $end['size'] > 4_194_304 || $end['offset'] + $end['size'] > $size) { return null; }
        $dir = (string) file_get_contents($path, false, null, $end['offset'], $end['size']);
        $names = [];
        for ($p = 0, $i = 0; $i < $end['total'] && $p + 46 <= strlen($dir); $i++) {
            if (substr($dir, $p, 4) !== "PK\x01\x02") { return null; }
            $len = unpack('vname/vextra/vcomment', substr($dir, $p + 28, 6));
            $names[] = substr($dir, $p + 46, $len['name']);
            $p += 46 + $len['name'] + $len['extra'] + $len['comment'];
        }
        return $names;
    }
}
