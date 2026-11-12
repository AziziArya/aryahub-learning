<?php
declare(strict_types=1);

namespace AryaHub\Http;

/** An error that is safe to show to the client. Anything else becomes a generic 500. */
final class HttpException extends \RuntimeException
{
    /** @param array<int, array{field: string, message: string}>|null $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?array $details = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $code, string $message): self { return new self(400, $code, $message); }
    public static function unauthorized(string $message = 'Sign in to continue.'): self { return new self(401, 'UNAUTHENTICATED', $message); }
    public static function forbidden(string $message = 'You do not have access to this.'): self { return new self(403, 'FORBIDDEN', $message); }
    public static function notFound(string $message = 'Not found.'): self { return new self(404, 'NOT_FOUND', $message); }
    public static function conflict(string $code, string $message): self { return new self(409, $code, $message); }
    /** @param array<int, array{field: string, message: string}> $issues */
    public static function validation(array $issues): self { return new self(400, 'VALIDATION_ERROR', 'Some fields need attention.', $issues); }
}
