<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Http\HttpException;
use AryaHub\Http\Principal;
use AryaHub\Http\Request;
use AryaHub\Http\SessionResolver;
use AryaHub\Security\Cookies;

/** Resolves the session cookie against the database on every request: role/status changes apply immediately. */
final class DbSessionResolver implements SessionResolver
{
    public function __construct(private readonly AuthService $auth, private readonly Cookies $cookies) {}

    public function resolve(Request $req): ?Principal
    {
        $token = $req->cookies[$this->cookies->name('session')] ?? '';
        return $token === '' ? null : $this->auth->resolveSession($token);
    }

    public function refusal(Request $req): HttpException
    {
        $token = $req->cookies[$this->cookies->name('session')] ?? '';
        return $token !== '' && $this->auth->wasReplaced($token)
            ? new HttpException(401, 'SESSION_REPLACED', 'You signed in on another device, so this session was closed.')
            : HttpException::unauthorized();
    }
}
