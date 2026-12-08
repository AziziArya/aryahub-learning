<?php
declare(strict_types=1);

use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Modules\Academic\FileType;

/** Admin attachments: content checks, limits, quota, deletion, and who may download. */
final class FileUploadTest extends ApiTestCase
{
    private string $dir;

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/aryahub-files-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/storage', 0700, true);
        $this->boot(['storage_path' => $this->dir . '/storage']);
    }

    private static function zip(array $names): string
    {
        $local = ''; $central = '';
        foreach ($names as $n) {
            $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 0, 0, 0, 0, 0, 0, strlen($n), 0, 0, 0, 0, 0, strlen($local)) . $n;
            $local .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, 0, 0, 0, 0, 0, 0, strlen($n), 0) . $n;
        }
        return $local . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($names), count($names), strlen($central), strlen($local), 0);
    }

    private function tmp(string $bytes): string
    {
        $p = tempnam($this->dir, 'up');
        file_put_contents($p, $bytes);
        return $p;
    }

    private function upload(Client $c, string $type, string $owner, string $name, string $bytes, array $headers = ['x-aryahub-upload' => '1']): Response
    {
        $path = $this->tmp($bytes);
        $file = ['file' => ['name' => $name, 'tmp_name' => $path, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK]];
        return $this->app['kernel']->handle(new Request('POST', '/api/admin/files', ['ownerType' => $type, 'ownerId' => $owner], $headers + ['content-type' => 'multipart/form-data; boundary=x'], $c->jar, '', '192.0.2.200', '', $file));
    }

    private function item(Client $adm, string $entity, array $body): string
    {
        return $this->json($adm->post("/api/admin/$entity", $body), 201)[rtrim($entity, 's')]['id'];
    }

    public function testContentDecidesNotTheName(): void
    {
        $ok = [
            'a.pdf' => "%PDF-1.7\n...", 'a.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
            'a.txt' => 'سلام', 'a.docx' => self::zip(['[Content_Types].xml', 'word/document.xml']), 'a.xlsx' => self::zip(['[Content_Types].xml', 'xl/workbook.xml']),
        ];
        foreach ($ok as $name => $bytes) { $this->assertTrue(FileType::detect($name, $this->tmp($bytes)) !== null, $name); }
        $bad = [
            'a.pdf' => '<html><script>1</script>', 'a.png' => '%PDF-1.7', 'a.jpg' => "\xFF\xD8\xFFnot an image", 'a.svg' => '<svg/>', 'a.html' => '<p>', 'a.php' => '<?php', 'a.zip' => self::zip(['x']),
            'a.docx' => self::zip(['evil.exe']), 'b.docx' => self::zip(['[Content_Types].xml', 'word/vbaProject.bin']), 'a.pptx' => self::zip(['[Content_Types].xml', 'word/document.xml']), 'c.txt' => "a\0b",
        ];
        foreach ($bad as $name => $bytes) { $this->assertSame(null, FileType::detect($name, $this->tmp($bytes)), $name); }
    }

    public function testUploadDownloadFollowsTheItemsVisibility(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $res = $this->item($adm, 'resources', ['title' => 'Handout', 'resourceType' => 'pdf', 'hasFile' => true, 'status' => 'draft']);
        $file = $this->json($this->upload($adm, 'resource', $res, '../../جزوه "۱".pdf', "%PDF-1.4 hello"), 201)['file'];
        $this->assertSame('جزوه ۱.pdf', $file['name']);
        $stored = $this->db->value('SELECT stored_name FROM content_files');
        $disk = $this->dir . '/storage/uploads/content/' . substr($stored, 0, 2) . '/' . $stored;
        $this->assertTrue(is_file($disk));
        $this->assertTrue(str_contains((string) file_get_contents($this->dir . '/storage/uploads/.htaccess'), 'denied'));

        $this->assertSame(404, $s->get("/api/files/{$file['id']}")->status, 'a draft item hides its files');
        $this->assertSame(200, $adm->get("/api/files/{$file['id']}")->status);
        $this->assertSame(200, $adm->patch("/api/admin/resources/$res", ['status' => 'published'])->status);
        $d = $s->get("/api/files/{$file['id']}");
        $this->assertSame(200, $d->status);
        $this->assertSame('%PDF-1.4 hello', $d->contents());
        $this->assertSame('application/octet-stream', $d->headers['Content-Type']);
        $this->assertSame('nosniff', $d->headers['X-Content-Type-Options']);
        $this->assertTrue(str_starts_with($d->headers['Content-Disposition'], 'attachment;'));
        $this->assertSame($file['id'], $this->json($s->get("/api/resources/$res"))['resource']['files'][0]['id']);
        $this->assertSame(401, $this->client()->get("/api/files/{$file['id']}")->status);

        $group = '00000000-0000-7000-8000-0000000000aa';
        $this->db->exec('INSERT INTO user_groups (id, name, created_at, updated_at) VALUES (?,?,?,?)', [$group, 'Other class', '2026-01-01', '2026-01-01']);
        $this->db->exec('UPDATE resources SET group_id = ? WHERE id = ?', [$group, $res]);
        $this->assertSame(404, $s->get("/api/files/{$file['id']}")->status, 'another group');

        $this->assertSame(403, $s->call('DELETE', "/api/admin/files/{$file['id']}")->status);
        $this->assertSame(200, $adm->delete("/api/admin/files/{$file['id']}")->status);
        $this->assertFalse(is_file($disk));
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM content_files'));
    }

    public function testRefusals(): void
    {
        $adm = $this->admin(); $s = $this->student();
        $a = $this->item($adm, 'assignments', ['title' => 'Homework']);
        $this->assertSame(403, $this->upload($s, 'assignment', $a, 'x.txt', 'x')->status);
        $this->assertSame(403, $this->upload($adm, 'assignment', $a, 'x.txt', 'x', [])->status, 'without the custom header');
        $this->assertSame(415, $this->upload($adm, 'assignment', $a, 'x.svg', '<svg/>')->status);
        $this->assertSame(422, $this->upload($adm, 'assignment', $a, 'x.txt', '')->status);
        $this->assertSame(200, $adm->put('/api/admin/files/limits', ['maxFileMb' => 1, 'quotaMb' => 10])->status);
        $this->assertSame(413, $this->upload($adm, 'assignment', $a, 'x.txt', str_repeat('a', 1_048_577))->status);
        $this->db->exec("UPDATE app_settings SET value = '0' WHERE name = 'upload_quota_mb'");
        $this->assertSame('QUOTA_EXCEEDED', $this->json($this->upload($adm, 'assignment', $a, 'x.txt', 'abc'), 409)['error']['code']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) FROM content_files'));
    }

    public function testWithoutTheMigrationNothingBreaks(): void
    {
        $adm = $this->admin();
        $a = $this->item($adm, 'assignments', ['title' => 'Homework', 'status' => 'published']);
        $this->db->exec("DELETE FROM schema_migrations WHERE name = '017_content_files.sql'");
        try {
            $this->assertSame([], $this->json($adm->get("/api/assignments/$a"))['assignment']['files']);
            $this->assertFalse($this->json($adm->get('/api/admin/files'))['limits']['available']);
            $this->assertSame('MIGRATION_PENDING', $this->json($this->upload($adm, 'assignment', $a, 'x.txt', 'x'), 409)['error']['code']);
        } finally {
            $this->db->exec("INSERT INTO schema_migrations (name, checksum, applied_at) VALUES ('017_content_files.sql', ?, UTC_TIMESTAMP(3))", [hash_file('sha256', dirname(__DIR__) . '/database/migrations/017_content_files.sql')]);
        }
    }
}
