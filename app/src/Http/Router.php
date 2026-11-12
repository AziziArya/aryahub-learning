<?php
declare(strict_types=1);

namespace AryaHub\Http;

/**
 * Route options:
 *   auth      'user' (DEFAULT: a valid session is required) | 'admin' | 'none' (must be chosen explicitly)
 *   rateLimit [maxHits, windowSeconds] per client IP
 * Default-deny means a forgotten option can never expose a route.
 */
final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: callable, opts: array<string, mixed>}> */
    private array $routes = [];

    /** @param callable(Request, array<string, string>): Response $handler @param array<string, mixed> $opts */
    public function add(string $method, string $pattern, callable $handler, array $opts = []): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = ['method' => $method, 'pattern' => $pattern, 'regex' => $regex, 'handler' => $handler, 'opts' => $opts];
    }

    /** @return array{handler: callable, params: array<string, string>, opts: array<string, mixed>, pattern: string} */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $r) {
            if (preg_match($r['regex'], $path, $m)) {
                if ($r['method'] === $method) {
                    $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                    return ['handler' => $r['handler'], 'params' => $params, 'opts' => $r['opts'], 'pattern' => $r['pattern']];
                }
                $allowed[] = $r['method'];
            }
        }
        if ($allowed !== []) {
            throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.', null, ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw HttpException::notFound();
    }

    /** @return list<array{method: string, pattern: string, auth: string}> For the route-audit test. */
    public function describe(): array
    {
        return array_map(static fn(array $r): array => ['method' => $r['method'], 'pattern' => $r['pattern'], 'auth' => (string) ($r['opts']['auth'] ?? 'user')], $this->routes);
    }
}
