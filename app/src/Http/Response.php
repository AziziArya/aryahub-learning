<?php
declare(strict_types=1);

namespace AryaHub\Http;

final class Response
{
    /** @var array<string, string> */
    public array $headers = [];
    /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
    public array $cookies = [];

    /**
     * Optional streamed body (large downloads): called at emit time with a writer, so the whole body never sits in memory.
     * When set, $body is ignored. @var (\Closure(callable(string): void): void)|null
     */
    public ?\Closure $stream = null;

    public function __construct(public int $status = 200, public string $body = '') {}

    /** @param \Closure(callable(string): void): void $producer */
    public static function streamed(\Closure $producer, string $contentType, int $status = 200): self
    {
        $r = new self($status);
        $r->stream = $producer;
        $r->headers['Content-Type'] = $contentType;
        return $r;
    }

    /**
     * A download built completely before anything is sent, so it can carry an exact Content-Length and a failure while building is still a
     * normal error. The body is kept in php://temp (memory up to 2 MiB, then a temporary file).
     * Content-Encoding "identity", "no-transform" and the no-gzip rule in public/.htaccess ask the web server not to compress it again.
     * @param \Closure(callable(string): void): void $producer
     */
    public static function download(\Closure $producer, string $contentType): self
    {
        $file = fopen('php://temp', 'w+b');
        $length = 0;
        $producer(static function (string $chunk) use ($file, &$length): void {
            if (fwrite($file, $chunk) !== strlen($chunk)) { throw new \RuntimeException('Could not buffer the download.'); }
            $length += strlen($chunk);
        });
        $r = self::streamed(static function (callable $write) use ($file): void {
            rewind($file);
            while (($chunk = fread($file, 65536)) !== false && $chunk !== '') { $write($chunk); }
        }, $contentType);
        $r->headers['Content-Length'] = (string) $length;
        $r->headers['Content-Encoding'] = 'identity';
        $r->headers['Cache-Control'] = 'no-store, no-transform';
        return $r;
    }

    /** The full body, running the stream into a buffer if there is one (tests and small responses only). */
    public function contents(): string
    {
        if ($this->stream === null) { return $this->body; }
        $out = '';
        ($this->stream)(static function (string $chunk) use (&$out): void { $out .= $chunk; });
        return $out;
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $r = new self($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        $r->headers['Content-Type'] = 'application/json; charset=utf-8';
        return $r;
    }

    public static function noContent(): self { return new self(204); }

    public static function html(string $html, int $status = 200): self
    {
        $r = new self($status, $html);
        $r->headers['Content-Type'] = 'text/html; charset=utf-8';
        return $r;
    }

    public static function redirect(string $location, int $status = 303): self
    {
        if (preg_match('/[\r\n]/', $location) || !str_starts_with($location, '/') || str_starts_with($location, '//')) {
            throw new \InvalidArgumentException('Redirects must be same-site absolute paths.');   // no open redirects, no header injection
        }
        $r = new self($status);
        $r->headers['Location'] = $location;
        return $r;
    }

    /** @param array<string, mixed> $options setcookie() options */
    public function cookie(string $name, string $value, array $options): self
    {
        $this->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
        return $this;
    }

    public function decoded(): mixed { return $this->body === '' ? null : json_decode($this->body, true); }

    public function emit(): void
    {
        $sized = isset($this->headers['Content-Length']);
        if ($sized) {   // the length counts our bytes only: no PHP compression, and nothing printed earlier may travel with them
            @ini_set('zlib.output_compression', '0');
            if (function_exists('apache_setenv')) { @apache_setenv('no-gzip', '1'); }
            while (ob_get_level() > 0 && @ob_end_clean()) {}
        }
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) { header($k . ': ' . $v); }
        foreach ($this->cookies as $c) { setcookie($c['name'], $c['value'], $c['options']); }
        if ($this->stream === null) {
            echo $this->body;
            return;
        }
        // Write through: shared hosting must not buffer a large export in memory. A buffer that cannot be removed (e.g. zlib) is left alone.
        while (ob_get_level() > 0 && @ob_end_flush()) {}
        try {
            ($this->stream)(static function (string $chunk): void { echo $chunk; flush(); });
        } catch (\Throwable $e) {
            // Headers are already sent, so the status cannot change any more: the download simply ends early. Details go to the log.
            error_log('[aryahub] stream aborted: ' . $e::class . ': ' . $e->getMessage());
        }
    }
}
