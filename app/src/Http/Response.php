<?php
declare(strict_types=1);

namespace AryaHub\Http;

final class Response
{
    /** @var array<string, string> */
    public array $headers = [];
    /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
    public array $cookies = [];

    public function __construct(public int $status = 200, public string $body = '') {}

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
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) { header($k . ': ' . $v); }
        foreach ($this->cookies as $c) { setcookie($c['name'], $c['value'], $c['options']); }
        echo $this->body;
    }
}
