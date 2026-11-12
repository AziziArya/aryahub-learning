<?php
declare(strict_types=1);

namespace AryaHub\Security;

use AryaHub\Core\Config;

/** One place that decides cookie attributes, so every cookie gets the same secure defaults. */
final class Cookies
{
    public function __construct(private readonly Config $config) {}

    /**
     * In production the name gets the __Host- prefix: browsers then accept it only if it is Secure, Path=/ and has no
     * Domain attribute, which stops sibling subdomains from planting or overwriting it.
     */
    public function name(string $logical): string
    {
        return ($this->config->isProduction() ? '__Host-' : '') . 'ah_' . $logical;
    }

    /** @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string} */
    public function options(int $ttlSeconds): array
    {
        return ['expires' => time() + $ttlSeconds, 'path' => '/', 'secure' => $this->config->isProduction(), 'httponly' => true, 'samesite' => 'Lax'];
    }

    /** @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string} */
    public function expired(): array
    {
        return ['expires' => 1, 'path' => '/', 'secure' => $this->config->isProduction(), 'httponly' => true, 'samesite' => 'Lax'];
    }
}
