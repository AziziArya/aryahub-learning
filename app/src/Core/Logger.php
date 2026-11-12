<?php
declare(strict_types=1);

namespace AryaHub\Core;

/** JSON-lines logger writing under storage/logs. Callers must never pass passwords, cookies, tokens or reset links. */
final class Logger
{
    public function __construct(private readonly string $dir, private readonly bool $enabled = true) {}

    /** @param array<string, mixed> $ctx */
    public function log(string $level, string $message, array $ctx = []): void
    {
        if (!$this->enabled) { return; }
        if (!is_dir($this->dir)) { @mkdir($this->dir, 0750, true); }
        $line = json_encode(['t' => gmdate('c'), 'level' => $level, 'msg' => $message] + $ctx, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        @file_put_contents($this->dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    /** @param array<string, mixed> $ctx */
    public function error(string $m, array $ctx = []): void { $this->log('error', $m, $ctx); }
    /** @param array<string, mixed> $ctx */
    public function warn(string $m, array $ctx = []): void { $this->log('warn', $m, $ctx); }
    /** @param array<string, mixed> $ctx */
    public function info(string $m, array $ctx = []): void { $this->log('info', $m, $ctx); }
}
