<?php
declare(strict_types=1);

namespace AryaHub\Setup;

use AryaHub\Http\HttpException;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Modules\Auth\AuthService;
use AryaHub\View\View;

/** /setup: run migrations, then create the first administrator. Guarded by the setup token; invisible when no token is configured. */
final class SetupController
{
    public function __construct(private readonly SetupService $setup, private readonly View $view, private readonly AuthService $auth) {}

    /** @param array<string, mixed>|null $result */
    private function page(Request $req, ?array $result = null, ?string $error = null, int $status = 200, ?string $notice = null): Response
    {
        $blocked = $this->setup->blocked();
        $pending = $this->setup->pending();
        return Response::html($this->view->render('setup', [
            'title' => 'Setup', 'checks' => $this->setup->preflight(), 'pending' => $pending, 'result' => $result, 'error' => $error, 'notice' => $notice,
            'blocked' => $blocked, 'needsAdmin' => !$blocked && $pending === [] && !$this->setup->adminExists(), 'base' => $req->basePath,
        ]), $status);
    }

    private function guard(Request $req): ?Response
    {
        if (!$this->setup->enabled()) { throw HttpException::notFound(); }   // looks like any unknown page when disabled
        if ($this->setup->throttled()) { return $this->page($req, null, 'Too many wrong tokens. Wait 15 minutes.', 429); }
        $token = $req->form()['token'] ?? '';
        if (!is_string($token) || !$this->setup->tokenMatches($token)) {
            $this->setup->recordFailure();
            return $this->page($req, null, 'The setup token is wrong.', 403);
        }
        $this->setup->clearFailures();
        return null;
    }

    public function show(Request $req): Response
    {
        if (!$this->setup->enabled()) { throw HttpException::notFound(); }
        return $this->page($req);
    }

    public function run(Request $req): Response
    {
        if ($denied = $this->guard($req)) { return $denied; }
        try {
            return $this->page($req, $this->setup->run());
        } catch (\Throwable $e) {
            return $this->page($req, null, 'Migration stopped: ' . $e->getMessage(), 500);
        }
    }

    public function createAdmin(Request $req): Response
    {
        if ($denied = $this->guard($req)) { return $denied; }
        if ($this->setup->adminExists()) { return $this->page($req, null, 'An administrator already exists. Use the admin account or the user management screen.', 409); }
        $f = $req->form();
        try {
            $this->auth->provisionUser((string) ($f['email'] ?? ''), (string) ($f['password'] ?? ''), trim((string) ($f['displayName'] ?? '')) ?: 'Administrator', 'admin');
        } catch (\InvalidArgumentException $e) {
            return $this->page($req, null, $e->getMessage(), 422);
        }
        return $this->page($req, null, null, 200, 'Administrator created. Sign in through the app, then set setup_token to an empty string in config/config.php.');
    }
}
