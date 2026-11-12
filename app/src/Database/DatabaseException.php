<?php
declare(strict_types=1);

namespace AryaHub\Database;

/**
 * Every database failure surfaces as this type, carrying the MariaDB errno. Messages are for logs only:
 * the Kernel turns them into a generic 500 and never shows them to visitors.
 */
final class DatabaseException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $errno, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function isDuplicateKey(): bool { return $this->errno === 1062; }
    public function isMissingTable(): bool { return $this->errno === 1146; }
}
