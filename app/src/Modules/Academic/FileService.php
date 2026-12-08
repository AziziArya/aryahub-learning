<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Core\Clock;
use AryaHub\Core\Ids;
use AryaHub\Core\Settings;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Response;
use AryaHub\Modules\Audit\AuditLog;

/**
 * Attachments of resources and assignments (table content_files, migration 017). Only the administrator uploads and deletes.
 * Files are stored under storage/uploads/content with random names and leave only through download(), which applies the
 * same visibility rule as the item they belong to. Before the migration every list is empty and uploading answers 409.
 */
final class FileService
{
    public const MIGRATION = '017_content_files.sql';
    public const DEFAULT_MAX_MB = 10;
    public const DEFAULT_QUOTA_MB = 500;
    private const MB = 1_048_576;
    /** owner type => [column, table] */
    private const OWNERS = ['resource' => ['resource_id', 'resources'], 'assignment' => ['assignment_id', 'assignments']];
    private ?bool $available = null;

    public function __construct(private readonly Database $db, private readonly Settings $settings, private readonly AuditLog $audit, private readonly string $storage) {}

    public function available(): bool
    {
        return $this->available ??= $this->db->value('SELECT 1 FROM schema_migrations WHERE name = ?', [self::MIGRATION]) !== null;
    }

    private function need(): void
    {
        if (!$this->available()) { throw HttpException::conflict('MIGRATION_PENDING', 'File upload needs database migration ' . self::MIGRATION . '.'); }
    }

    /** "8M", "1G", "512K" or plain bytes; 0 and -1 mean no limit (null). */
    public static function iniBytes(string $v): ?int
    {
        $v = trim($v);
        $n = (int) $v;
        if ($n <= 0) { return null; }
        return $n * match (strtoupper(substr($v, -1))) { 'G' => 1 << 30, 'M' => 1 << 20, 'K' => 1 << 10, default => 1 };
    }

    /** @return array<string, mixed> what the upload panel shows. maxFile is the smallest of the app's and PHP's limits. */
    public function limits(): array
    {
        $appMax = (int) $this->settings->get('upload_max_mb', (string) self::DEFAULT_MAX_MB) * self::MB;
        $upload = self::iniBytes((string) ini_get('upload_max_filesize'));
        $post = self::iniBytes((string) ini_get('post_max_size'));
        $max = min(array_filter([$appMax, $upload, $post === null ? null : max(0, $post - 8192)], static fn(?int $v): bool => $v !== null));
        return [
            'available' => $this->available(), 'settingsAvailable' => $this->settings->available(),
            'maxFile' => $max, 'appMaxFile' => $appMax, 'phpUploadMax' => $upload, 'phpPostMax' => $post,
            'quota' => (int) $this->settings->get('upload_quota_mb', (string) self::DEFAULT_QUOTA_MB) * self::MB,
            'used' => $this->available() ? (int) $this->db->value('SELECT COALESCE(SUM(size_bytes), 0) FROM content_files') : 0,
            'extensions' => FileType::extensions(),
        ];
    }

    public function setLimits(Principal $actor, ?int $maxMb, ?int $quotaMb): void
    {
        if ($maxMb !== null) { $this->settings->set('upload_max_mb', (string) $maxMb); }
        if ($quotaMb !== null) { $this->settings->set('upload_quota_mb', (string) $quotaMb); }
        $this->audit->audit($actor->userId, 'files.limits_changed', 'settings', null, array_filter(['maxMb' => $maxMb, 'quotaMb' => $quotaMb]));
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function row(array $r): array
    {
        return ['id' => $r['id'], 'name' => $r['original_name'], 'extension' => $r['extension'], 'size' => (int) $r['size_bytes'], 'createdAt' => Clock::iso($r['created_at'])];
    }

    /** The files of one item. The caller has already checked that the item may be seen. @return list<array<string, mixed>> */
    public function of(string $type, string $ownerId): array
    {
        if (!$this->available()) { return []; }
        [$col] = self::OWNERS[$type];
        return array_map(self::row(...), $this->db->all("SELECT * FROM content_files WHERE $col = ? ORDER BY created_at, id", [$ownerId]));
    }

    private static function cleanName(string $name): string
    {
        $name = mb_scrub(basename(str_replace('\\', '/', $name)));
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}"<>:|?*]+/u', '', $name), ' .');
        if (mb_strlen($name) <= 200) { return $name; }
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        return mb_substr($name, 0, 190) . '.' . mb_substr($ext, 0, 8);
    }

    private function path(string $stored): string { return $this->storage . '/uploads/content/' . substr($stored, 0, 2) . '/' . $stored; }

    /** @param array{name: string, tmp_name: string, size: int, error: int}|null $file @return array<string, mixed> */
    public function store(Principal $actor, string $type, string $ownerId, ?array $file): array
    {
        $this->need();
        [$col, $table] = self::OWNERS[$type];
        $this->db->one("SELECT 1 FROM $table WHERE id = ?", [$ownerId]) ?? throw HttpException::notFound('Not found.');
        if ($file === null || $file['error'] === UPLOAD_ERR_NO_FILE) { throw HttpException::validation([['field' => 'file', 'message' => 'Choose a file.']]); }
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) { throw self::tooLarge(); }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_file($file['tmp_name'])) { throw new HttpException(400, 'UPLOAD_FAILED', 'The file did not arrive completely. Try again.'); }

        $limits = $this->limits();
        $size = (int) filesize($file['tmp_name']);   // measured, not taken from the request
        if ($size > $limits['maxFile']) { throw self::tooLarge(); }
        if ($size === 0) { throw new HttpException(422, 'FILE_EMPTY', 'The file is empty.'); }
        if ($limits['used'] + $size > $limits['quota']) { throw new HttpException(409, 'QUOTA_EXCEEDED', 'There is not enough space left for this file.'); }
        $name = self::cleanName($file['name']);
        $kind = $name === '' ? null : FileType::detect($name, $file['tmp_name']);
        if ($kind === null) { throw new HttpException(415, 'FILE_TYPE_NOT_ALLOWED', 'This file type is not accepted, or the content does not match the name.'); }

        $stored = bin2hex(random_bytes(16));
        $target = $this->path($stored);
        $this->prepare(dirname($target));
        // Under a web server only a real upload may be moved; the command line (tests) has no uploads.
        $moved = PHP_SAPI === 'cli' ? copy($file['tmp_name'], $target) : move_uploaded_file($file['tmp_name'], $target);
        if (!$moved) { throw new \RuntimeException('Could not store the uploaded file.'); }
        @chmod($target, 0640);

        $id = Ids::uuidv7();
        try {
            $this->db->transaction(function () use ($id, $col, $ownerId, $name, $stored, $kind, $size, $actor, $type): void {
                $this->db->exec("INSERT INTO content_files (id, $col, original_name, stored_name, extension, mime, size_bytes, uploaded_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)",
                    [$id, $ownerId, $name, $stored, $kind['extension'], $kind['mime'], $size, $actor->userId, Clock::db()]);
                $this->audit->audit($actor->userId, 'files.uploaded', $type, $ownerId, ['fileId' => $id, 'size' => $size]);
            });
        } catch (\Throwable $e) {
            @unlink($target);
            throw $e;
        }
        return self::row($this->db->one('SELECT * FROM content_files WHERE id = ?', [$id]));
    }

    public static function tooLarge(): HttpException { return new HttpException(413, 'FILE_TOO_LARGE', 'The file is larger than the allowed size.'); }

    private function prepare(string $dir): void
    {
        $root = $this->storage . '/uploads';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) { throw new \RuntimeException('Cannot create the upload folder.'); }
        if (!is_file("$root/.htaccess")) {   // a second line of defence if storage sits inside the web root
            file_put_contents("$root/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        }
    }

    /** Removes files whose rows are already deleted. @param list<string> $names */
    public function unlinkStored(array $names): void
    {
        foreach ($names as $name) {
            $path = $this->path($name);
            if (is_file($path)) { @unlink($path); }
        }
    }

    public function delete(Principal $actor, string $id): void
    {
        $this->need();
        $r = $this->db->one('SELECT * FROM content_files WHERE id = ?', [$id]) ?? throw HttpException::notFound('File not found.');
        $path = $this->path($r['stored_name']);
        if (is_file($path) && !unlink($path)) { throw new \RuntimeException('Could not delete the file from disk.'); }
        $this->db->transaction(function () use ($r, $id, $actor): void {
            $this->db->exec('DELETE FROM content_files WHERE id = ?', [$id]);
            $this->audit->audit($actor->userId, 'files.deleted', $r['resource_id'] !== null ? 'resource' : 'assignment', $r['resource_id'] ?? $r['assignment_id'], ['fileId' => $id]);
        });
    }

    /** Always an attachment and always application/octet-stream: nothing uploaded is ever rendered by the browser. Not recorded. */
    public function download(Principal $u, string $id): Response
    {
        $missing = HttpException::notFound('File not found.');
        if (!$this->available()) { throw $missing; }
        $r = $this->db->one('SELECT * FROM content_files WHERE id = ?', [$id]) ?? throw $missing;
        if (!$u->isAdmin()) {
            [$col, $table] = self::OWNERS[$r['resource_id'] !== null ? 'resource' : 'assignment'];
            $this->db->one("SELECT 1 FROM $table t WHERE t.id = ? AND " . AcademicService::visible('t'), [$r[$col], $u->userId]) ?? throw $missing;
        }
        $path = $this->path($r['stored_name']);
        if (!is_file($path)) { throw $missing; }
        $res = Response::streamed(static function (callable $write) use ($path): void {
            $h = fopen($path, 'rb');
            while (($chunk = fread($h, 65536)) !== false && $chunk !== '') { $write($chunk); }
            fclose($h);
        }, 'application/octet-stream');
        $res->headers['Content-Disposition'] = 'attachment; filename="file.' . $r['extension'] . '"; filename*=UTF-8\'\'' . rawurlencode($r['original_name']);
        $res->headers['Content-Length'] = (string) filesize($path);
        $res->headers['Content-Encoding'] = 'identity';
        $res->headers['Cache-Control'] = 'no-store, no-transform';
        $res->headers['Content-Security-Policy'] = "default-src 'none'; sandbox";
        $res->headers['X-Content-Type-Options'] = 'nosniff';
        return $res;
    }
}
