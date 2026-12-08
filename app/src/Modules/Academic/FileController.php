<?php
declare(strict_types=1);

namespace AryaHub\Modules\Academic;

use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class FileController
{
    public function __construct(private readonly FileService $files) {}

    private function me(Request $r): Principal { return $r->principal ?? throw HttpException::unauthorized(); }

    private static function uuid(string $field, mixed $v): string
    {
        return Validator::validate([$field => $v], [$field => ['type' => 'string', 'uuid' => true, 'required' => true]])[$field];
    }

    /** Limits and usage; with ownerType and ownerId also that item's files. */
    public function index(Request $r): Response
    {
        $q = Validator::query($r->query, ['ownerType' => ['type' => 'string', 'enum' => ['resource', 'assignment']], 'ownerId' => ['type' => 'string', 'uuid' => true]]);
        $files = isset($q['ownerType'], $q['ownerId']) ? $this->files->of($q['ownerType'], $q['ownerId']) : [];
        return Response::json(['files' => $files, 'limits' => $this->files->limits()]);
    }

    /** multipart/form-data with one "file". A custom header is required, which a cross-site HTML form cannot send. */
    public function upload(Request $r): Response
    {
        if ($r->header('x-aryahub-upload') !== '1') { throw HttpException::forbidden('Cross-origin request blocked.'); }
        // PHP drops the whole body when it exceeds post_max_size, so say that instead of "no file".
        $post = FileService::iniBytes((string) ini_get('post_max_size'));
        if ($r->files === [] && $post !== null && (int) ($r->header('content-length') ?? 0) > $post) { throw FileService::tooLarge(); }
        $in = Validator::query($r->query, ['ownerType' => ['type' => 'string', 'required' => true, 'enum' => ['resource', 'assignment']], 'ownerId' => ['type' => 'string', 'required' => true, 'uuid' => true]]);
        return Response::json(['file' => $this->files->store($this->me($r), $in['ownerType'], $in['ownerId'], $r->files['file'] ?? null)], 201);
    }

    public function delete(Request $r, array $p): Response
    {
        $this->files->delete($this->me($r), self::uuid('id', $p['id'] ?? ''));
        return Response::json(['deleted' => true]);
    }

    public function limits(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['maxFileMb' => ['type' => 'int', 'min' => 1, 'max' => 200], 'quotaMb' => ['type' => 'int', 'min' => 10, 'max' => 20000]]);
        $this->files->setLimits($this->me($r), $in['maxFileMb'] ?? null, $in['quotaMb'] ?? null);
        return Response::json(['limits' => $this->files->limits()]);
    }

    public function download(Request $r, array $p): Response { return $this->files->download($this->me($r), self::uuid('id', $p['id'] ?? '')); }
}
