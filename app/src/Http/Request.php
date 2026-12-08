<?php
declare(strict_types=1);

namespace AryaHub\Http;

use AryaHub\Core\Config;

final class Request
{
    public ?Principal $principal = null;
    private mixed $decoded = null;
    private bool $parsed = false;

    /** @param array<string, string> $query @param array<string, string> $headers lower-cased names @param array<string, string> $cookies */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly string $rawBody = '',
        public readonly string $ip = '0.0.0.0',
        /** URL prefix the app is installed under: '' at the domain root, '/learning' in a sub-folder. $path never contains it. */
        public readonly string $basePath = '',
        /** Uploaded files (multipart). @var array<string, array{name: string, tmp_name: string, size: int, error: int}> */
        public readonly array $files = [],
    ) {}

    /**
     * The install prefix, taken from the front controller's own URL (SCRIPT_NAME is set by the web server, not the client):
     * '/index.php' gives '', '/learning/index.php' gives '/learning'. Anything with unexpected characters gives ''.
     */
    public static function basePathFrom(string $scriptName): string
    {
        $script = (string) (parse_url($scriptName, PHP_URL_PATH) ?: '');
        $base = rtrim(dirname(str_replace('\\', '/', $script)), '/');
        return preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $base) === 1 && !preg_match('#/\.\.?(/|$)#', $base) ? $base : '';
    }

    /** Removes the install prefix from a URL path: ('/learning/api/x', '/learning') gives '/api/x'. Paths outside the prefix stay as they are. */
    public static function stripBasePath(string $path, string $base): string
    {
        if ($base === '' || ($path !== $base && !str_starts_with($path, $base . '/'))) {
            return $path;
        }
        return substr($path, strlen($base)) ?: '/';
    }

    public static function fromGlobals(Config $config): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) { $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE']; }
        if (isset($_SERVER['CONTENT_LENGTH'])) { $headers['content-length'] = (string) $_SERVER['CONTENT_LENGTH']; }
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $proxy = $config->trustedProxyHeader();
        if ($proxy !== null) {
            $fwd = $headers[strtolower($proxy)] ?? '';
            if ($fwd !== '' && filter_var(trim(explode(',', $fwd)[0]), FILTER_VALIDATE_IP)) {
                $ip = trim(explode(',', $fwd)[0]);
            }
        }
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
        $base = self::basePathFrom((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $path = self::stripBasePath($path, $base);
        // Reading is capped one byte past the limit so oversized bodies are detected without buffering them all.
        $body = (string) file_get_contents('php://input', false, null, 0, 1_048_577);
        return new self(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), rawurldecode($path), array_map('strval', $_GET), $headers, array_map('strval', $_COOKIE), $body, $ip, $base, self::uploads($_FILES));
    }

    /** Single files only: array-style fields are ignored. @param array<string, mixed> $raw @return array<string, array{name: string, tmp_name: string, size: int, error: int}> */
    private static function uploads(array $raw): array
    {
        $out = [];
        foreach ($raw as $field => $f) {
            if (is_array($f) && is_string($f['name'] ?? null) && is_string($f['tmp_name'] ?? null)) {
                $out[(string) $field] = ['name' => $f['name'], 'tmp_name' => $f['tmp_name'], 'size' => (int) ($f['size'] ?? 0), 'error' => (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE)];
            }
        }
        return $out;
    }

    public function header(string $name): ?string { return $this->headers[strtolower($name)] ?? null; }

    public function userAgent(): ?string { return $this->header('user-agent'); }

    /** Parsed application/x-www-form-urlencoded body (HTML forms). @return array<string, mixed> */
    public function form(): array
    {
        if (!str_starts_with(strtolower($this->header('content-type') ?? ''), 'application/x-www-form-urlencoded')) {
            return [];
        }
        parse_str($this->rawBody, $out);
        return $out;
    }

    /** Parsed JSON body. Rejects non-JSON content types (a cross-site HTML form cannot send application/json without a CORS preflight). */
    public function json(): mixed
    {
        if ($this->parsed) {
            return $this->decoded;
        }
        $this->parsed = true;
        if ($this->rawBody === '') {
            return $this->decoded = [];
        }
        if (strlen($this->rawBody) > 1_048_576) {
            throw new HttpException(413, 'PAYLOAD_TOO_LARGE', 'The request is too large.');
        }
        if (!str_starts_with(strtolower($this->header('content-type') ?? ''), 'application/json')) {
            throw new HttpException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Send the request as application/json.');
        }
        try {
            return $this->decoded = json_decode($this->rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw HttpException::badRequest('BAD_REQUEST', 'The request could not be understood.');
        }
    }
}
