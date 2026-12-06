<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

use AryaHub\Http\Principal;
use AryaHub\Security\Cookies;
use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class AuthController
{
    public function __construct(private readonly AuthService $auth, private readonly Cookies $cookies, private readonly int $sessionTtl = 14 * 86400) {}

    private static function email(): array { return ['type' => 'string', 'trim' => true, 'lower' => true, 'max' => 254, 'email' => true, 'required' => true]; }
    private static function newPassword(): array { return ['type' => 'string', 'required' => true, 'min' => 10, 'max' => 128]; }
    private static function displayName(): array { return ['type' => 'string', 'trim' => true, 'min' => 1, 'max' => 60, 'regex' => '/^(?:[^\p{C}]|\x{200C})+$/u', 'message' => 'Contains invalid characters.']; }

    /** @param array<string, mixed> $g */
    private function withCookies(Response $r, array $g): Response
    {
        $r->cookie($this->cookies->name('session'), $g['sessionToken'], $this->cookies->options($this->sessionTtl));
        $r->cookie($this->cookies->name('device'), $g['deviceCookie'], $this->cookies->options(400 * 86400));   // browsers cap cookie life at ~400 days
        return $r;
    }

    private function client(Request $req): array
    {
        return ['deviceCookie' => $req->cookies[$this->cookies->name('device')] ?? null, 'userAgent' => $req->userAgent()];
    }

    private function caller(Request $req): Principal { return $req->principal ?? throw HttpException::unauthorized(); }

    public function register(Request $req): Response
    {
        $body = $req->json();
        if (is_array($body) && is_string($body['displayName'] ?? null)) { $body['displayName'] = PersonName::normalize($body['displayName']); }
        $in = Validator::validate($body, ['email' => self::email(), 'password' => self::newPassword(), 'displayName' => self::displayName() + ['required' => true], 'inviteCode' => ['type' => 'string', 'max' => 200]]);
        if (!PersonName::isFullName($in['displayName'])) { throw HttpException::badRequest('FULL_NAME_REQUIRED', 'Enter your first name and last name.'); }
        $g = $this->auth->register($in, $this->client($req));
        return $this->withCookies(Response::json(['user' => $g['user']], 201), $g);
    }

    public function login(Request $req): Response
    {
        $in = Validator::validate($req->json(), ['email' => self::email(), 'password' => ['type' => 'string', 'required' => true, 'min' => 1, 'max' => 128]]);
        $g = $this->auth->login($in, $this->client($req));
        return $this->withCookies(Response::json(['user' => $g['user']]), $g);
    }

    public function logout(Request $req): Response
    {
        if ($req->principal !== null) { $this->auth->logout($req->principal); }
        return Response::noContent()->cookie($this->cookies->name('session'), '', $this->cookies->expired());
    }

    public function me(Request $req): Response { return Response::json(['user' => $this->auth->getUser($this->caller($req)->userId)]); }

    public function updateProfile(Request $req): Response
    {
        $body = $req->json();
        if (is_array($body) && is_string($body['displayName'] ?? null)) { $body['displayName'] = PersonName::normalize($body['displayName']); }
        $patch = Validator::validate($body, ['displayName' => self::displayName(), 'timezone' => ['type' => 'string', 'max' => 64, 'timezone' => true], 'language' => ['type' => 'string', 'regex' => '/^[a-z]{2}(-[A-Z]{2})?$/', 'message' => 'Use a language code like en or de.'], 'showOnLeaderboard' => ['type' => 'bool']]);
        if ($patch === []) { throw HttpException::validation([['field' => '', 'message' => 'Nothing to update.']]); }
        // A changed name needs a first and a last name; sending the current name back (older one-word accounts) is not a change.
        $caller = $this->caller($req);
        if (isset($patch['displayName']) && $patch['displayName'] !== PersonName::normalize($caller->displayName) && !PersonName::isFullName($patch['displayName'])) {
            throw HttpException::badRequest('FULL_NAME_REQUIRED', 'Enter your first name and last name.');
        }
        return Response::json(['user' => $this->auth->updateProfile($caller->userId, $patch)]);
    }

    public function changePassword(Request $req): Response
    {
        $in = Validator::validate($req->json(), ['currentPassword' => ['type' => 'string', 'required' => true, 'min' => 1, 'max' => 128], 'newPassword' => self::newPassword()]);
        $this->auth->changePassword($this->caller($req), $in['currentPassword'], $in['newPassword']);
        return Response::noContent();
    }

    public function forgotPassword(Request $req): Response
    {
        $in = Validator::validate($req->json(), ['email' => self::email()]);
        $this->auth->requestPasswordReset($in['email'], $req->basePath);
        return Response::json(['message' => 'If an account exists for that email, a reset link has been sent.'], 202);
    }

    public function resetPassword(Request $req): Response
    {
        $in = Validator::validate($req->json(), ['token' => ['type' => 'string', 'required' => true, 'min' => 20, 'max' => 200], 'password' => self::newPassword()]);
        $this->auth->resetPassword($in['token'], $in['password']);
        return Response::noContent();
    }

    public function sessions(Request $req): Response { return Response::json(['sessions' => $this->auth->listSessions($this->caller($req))]); }

    /** @param array<string, string> $p */
    public function revokeSession(Request $req, array $p): Response
    {
        Validator::validate(['id' => $p['id'] ?? ''], ['id' => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        $this->auth->revokeOwnSession($this->caller($req), $p['id']);
        return Response::noContent();
    }
}
