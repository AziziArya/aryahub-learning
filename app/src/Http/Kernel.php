<?php
declare(strict_types=1);

namespace AryaHub\Http;

use AryaHub\Core\Config;
use AryaHub\Core\Logger;
use AryaHub\Security\Csrf;
use AryaHub\Security\RateLimiter;
use AryaHub\View\View;

/**
 * Request pipeline: CSRF origin check -> route match -> rate limits -> session -> authorization -> CSRF token -> handler.
 * Authorization is enforced here from the route's declared `auth` option, never inside handlers, and DEFAULTS TO DENY.
 * Route options: auth ('user' default | 'admin' | 'none'), rateLimit [max, windowSeconds], skipGlobalLimit (bool), csrf (bool: require a token), temporaryAllowed (bool: usable while the password is a temporary one).
 *
 * Rate-limit subjects: a signed-in caller is counted per user+IP, an anonymous caller per IP. Students of one class often share a
 * single NAT address, so IP alone must never be the primary budget; an IP-wide ceiling remains only as a high secondary guard.
 */
final class Kernel
{
    public function __construct(
        private readonly Router $router,
        private readonly SessionResolver $sessions,
        private readonly RateLimiter $limiter,
        private readonly Csrf $csrf,
        private readonly Config $config,
        private readonly Logger $log,
        private readonly View $view,
    ) {}

    public function router(): Router { return $this->router; }

    public function handle(Request $req): Response
    {
        if ($req->method === 'HEAD') {   // uptime monitors use HEAD: answer exactly like GET, without the body
            $res = $this->handle(new Request('GET', $req->path, $req->query, $req->headers, $req->cookies, $req->rawBody, $req->ip, $req->basePath));
            $res->body = '';
            $res->stream = null;
            return $res;
        }
        $requestId = bin2hex(random_bytes(6));
        try {
            $res = $this->dispatch($req);
        } catch (HttpException $e) {
            $res = $this->error($req, $e->status, $e->errorCode, $e->getMessage(), $e->details);
            foreach ($e->headers as $k => $v) { $res->headers[$k] = $v; }
        } catch (\Throwable $e) {
            // Details go to the log only. The visitor gets a generic message plus an id the owner can search for in the log.
            $this->log->error('Unhandled error', ['requestId' => $requestId, 'class' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine(), 'method' => $req->method, 'path' => $req->path]);
            $res = $this->error($req, 500, 'INTERNAL', 'Something went wrong on our side. Try again in a moment.', null, $requestId);
        }
        return $this->secure($res);
    }

    private function dispatch(Request $req): Response
    {
        $this->checkOrigin($req);
        $route = $this->router->match($req->method, $req->path);
        $opts = $route['opts'];
        $unsafe = !in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true);

        $req->principal = $this->sessions->resolve($req);   // resolved first so limits can be keyed by user, not just by IP
        $subject = $req->principal !== null ? $req->principal->userId . '|' . $req->ip : $req->ip;
        if ($unsafe) {
            if (!($opts['skipGlobalLimit'] ?? false)) { $this->limiter->hit('global-unsafe', $subject, 120, 60); }
            $this->limiter->hit('ip-unsafe', $req->ip, $this->config->ipUnsafePerMinute(), 60);   // secondary guard, shared-NAT safe
        }
        if (isset($opts['rateLimit'])) { $this->limiter->hit('route:' . $req->method . ':' . $route['pattern'], $subject, $opts['rateLimit'][0], $opts['rateLimit'][1]); }

        $need = $opts['auth'] ?? 'user';
        if ($need !== 'none') {
            if ($req->principal === null) { throw $this->sessions->refusal($req); }
            if ($need === 'admin' && !$req->principal->isAdmin()) { throw HttpException::forbidden('This area is for administrators.'); }
            // A temporary password opens only what is needed to replace it.
            if ($req->principal->mustChangePassword && !($opts['temporaryAllowed'] ?? false)) {
                throw new HttpException(403, 'PASSWORD_CHANGE_REQUIRED', 'Choose a new password first.');
            }
        }
        if ($unsafe && ($opts['csrf'] ?? false)) {
            $token = $req->header('x-csrf-token') ?? (is_string($req->form()['_csrf'] ?? null) ? $req->form()['_csrf'] : null);
            if (!$this->csrf->verify($token, $req->principal?->sessionId ?? '')) {
                throw new HttpException(403, 'CSRF_INVALID', 'Your session expired. Reload the page and try again.');
            }
        }
        $res = ($route['handler'])($req, $route['params']);
        return $res instanceof Response ? $res : throw new \LogicException('Route handlers must return a Response.');
    }

    /** CSRF defence in depth on top of SameSite=Lax cookies: refuse unsafe requests a browser reports as coming from elsewhere. */
    private function checkOrigin(Request $req): void
    {
        if (in_array($req->method, ['GET', 'HEAD', 'OPTIONS'], true)) { return; }
        $allowed = [$this->config->appUrl()];
        if (!$this->config->isProduction()) { array_push($allowed, 'http://localhost:8000', 'http://127.0.0.1:8000'); }
        $origin = $req->header('origin');
        if (($origin !== null && !in_array($origin, $allowed, true)) || $req->header('sec-fetch-site') === 'cross-site') {
            throw HttpException::forbidden('Cross-origin request blocked.');
        }
    }

    /** @param array<int, array{field: string, message: string}>|null $details */
    private function error(Request $req, int $status, string $code, string $message, ?array $details, ?string $requestId = null): Response
    {
        if (str_starts_with($req->path, '/api/') || $req->path === '/api') {
            return Response::json(['error' => ['code' => $code, 'message' => $message] + ($details !== null ? ['details' => $details] : []) + ($requestId !== null ? ['requestId' => $requestId] : [])], $status);
        }
        try {
            return Response::html($this->view->render('error', ['title' => 'Error ' . $status, 'status' => $status, 'message' => $message, 'requestId' => $requestId, 'base' => $req->basePath]), $status);
        } catch (\Throwable) {
            return new Response($status, 'Error ' . $status);   // the error page itself must never fail
        }
    }

    private function secure(Response $r): Response
    {
        $r->headers += [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
        ];
        if ($this->config->isProduction()) { $r->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains'; }
        return $r;
    }
}
