<?php
declare(strict_types=1);

namespace AryaHub\Core;

/**
 * Typed view of config/config.php. Shared hosting has no dependable environment variables, so configuration is a PHP file
 * kept OUTSIDE the web root (never in public_html) and never committed.
 */
final class Config
{
    /** Databases this application must never be pointed at (the owner's pre-existing, unrelated database). */
    public const FORBIDDEN_DATABASES = ['aryahubi_comments'];

    /** @param array<string, mixed> $c */
    private function __construct(private readonly array $c) {}

    /** @param array<string, mixed> $c */
    public static function fromArray(array $c): self
    {
        $env = $c['env'] ?? 'production';
        if (!in_array($env, ['development', 'test', 'production'], true)) {
            throw new \InvalidArgumentException("config 'env' must be development, test or production.");
        }
        $url = rtrim((string) ($c['app_url'] ?? ''), '/');
        if (!preg_match('#^https?://[^/\s]+$#', $url)) {
            throw new \InvalidArgumentException("config 'app_url' must look like https://aryahub.ir (scheme and host only).");
        }
        foreach (['host', 'name', 'user', 'pass'] as $k) {
            if (!isset($c['db'][$k]) || !is_string($c['db'][$k]) || ($k !== 'pass' && $c['db'][$k] === '')) {
                throw new \InvalidArgumentException("config 'db.$k' is required.");
            }
        }
        if (in_array(strtolower($c['db']['name']), self::FORBIDDEN_DATABASES, true)) {
            throw new \InvalidArgumentException("config 'db.name' points at a protected database that this application must not use. Create a dedicated database.");
        }
        $token = $c['setup_token'] ?? null;
        if ($token !== null && $token !== '' && strlen((string) $token) < 24) {
            throw new \InvalidArgumentException("config 'setup_token' must be at least 24 characters (or empty to disable /setup).");
        }
        if ($env === 'production') {
            if (!str_starts_with($url, 'https://')) {
                throw new \InvalidArgumentException("config 'app_url' must be https:// in production (cookies are Secure).");
            }
            if (strlen((string) ($c['app_secret'] ?? '')) < 32 || str_contains((string) $c['app_secret'], 'CHANGE_ME')) {
                throw new \InvalidArgumentException("config 'app_secret' must be at least 32 random characters in production.");
            }
            if (($c['password']['algo'] ?? 'argon2id') === 'argon2id' && ($c['password']['memory_kib'] ?? 19456) < 19456) {
                throw new \InvalidArgumentException('password.memory_kib must be >= 19456 in production.');
            }
            if ($c['db']['pass'] === '' || str_contains($c['db']['pass'], 'CHANGE_ME') || str_contains((string) $token, 'CHANGE_ME')) {
                throw new \InvalidArgumentException('config still contains CHANGE_ME placeholders.');
            }
        }
        $c['app_url'] = $url;
        $c['env'] = $env;
        return new self($c);
    }

    public static function load(string $root, ?string $file = null): self
    {
        $file ??= $root . '/config/config.php';
        if (!is_file($file)) {
            throw new \RuntimeException('config/config.php is missing. Copy config/config.example.php to config/config.php and fill it in.');
        }
        $c = require $file;
        if (!is_array($c)) {
            throw new \RuntimeException('config/config.php must return an array.');
        }
        $c['root'] ??= $root;
        return self::fromArray($c);
    }

    public function env(): string { return $this->c['env']; }
    public function isProduction(): bool { return $this->c['env'] === 'production'; }
    public function appUrl(): string { return $this->c['app_url']; }
    /** @return array<string, mixed> */
    public function db(): array { return $this->c['db']; }
    public function secret(): string { return (string) ($this->c['app_secret'] ?? 'insecure-non-production-secret-0123456789abcdef'); }
    public function inviteCode(): ?string { $v = $this->c['registration_invite_code'] ?? null; return $v === '' ? null : $v; }
    public function defaultGroupName(): string { return (string) ($this->c['default_group_name'] ?? 'Pilot Class'); }
    public function maxRecognizedDevices(): int { return (int) ($this->c['max_recognized_devices'] ?? 2); }
    public function sessionIdleDays(): int { return (int) ($this->c['session_idle_days'] ?? 14); }
    public function sessionMaxDays(): int { return (int) ($this->c['session_max_days'] ?? 60); }
    /** @return array{algo?: string, memory_kib?: int, time_cost?: int, bcrypt_cost?: int} */
    public function password(): array { return $this->c['password'] ?? []; }
    /** @return array{driver?: string, from_address?: string, from_name?: string} */
    public function mail(): array { return $this->c['mail'] ?? []; }
    /** E-mailed reset links are off unless switched on: the platform has no dependable outgoing mail. */
    public function passwordResetEmail(): bool { return (bool) ($this->c['password_reset_email'] ?? false); }
    /** Secondary, IP-wide ceiling for unsafe requests (a whole class may share one NAT address, so this is deliberately high). */
    public function ipUnsafePerMinute(): int { return (int) ($this->c['rate_limit_ip_unsafe_per_min'] ?? 3000); }
    /** @return array<string, int> overrides for Gamification\XpRules::DEFAULTS */
    public function xp(): array { return (array) ($this->c['xp'] ?? []); }
    /** @return array<string, int> overrides for Community\CommunityService::LIMITS */
    public function community(): array { return (array) ($this->c['community'] ?? []); }
    public function rateLimitEnabled(): bool { return (bool) ($this->c['rate_limit_enabled'] ?? true); }
    /** Header carrying the real client IP behind a trusted proxy/CDN (e.g. 'CF-Connecting-IP'); null = use REMOTE_ADDR. */
    public function trustedProxyHeader(): ?string { return $this->c['trusted_proxy_header'] ?? null; }
    public function setupToken(): ?string { $v = $this->c['setup_token'] ?? null; return $v === '' ? null : $v; }
    public function root(): string { return (string) ($this->c['root'] ?? dirname(__DIR__, 3)); }
    public function storagePath(): string { return (string) ($this->c['storage_path'] ?? $this->root() . '/storage'); }
    public function templatesPath(): string { return (string) ($this->c['templates_path'] ?? $this->root() . '/templates'); }
    public function migrationsPath(): string { return (string) ($this->c['migrations_path'] ?? $this->root() . '/database/migrations'); }
}
