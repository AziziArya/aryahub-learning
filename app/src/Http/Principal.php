<?php
declare(strict_types=1);

namespace AryaHub\Http;

/** The authenticated caller as seen by the Kernel; built per request from the database session (never from client data). */
final class Principal
{
    public function __construct(
        public readonly string $userId,
        public readonly string $role,
        public readonly string $sessionId,
        public readonly string $deviceId = '',
        public readonly string $email = '',
        public readonly string $displayName = '',
        public readonly string $accountStatus = 'active',
        public readonly bool $mustChangePassword = false,
    ) {}

    public function isAdmin(): bool { return $this->role === 'admin'; }

    /** The administrator account manages and reads; it does not take part as a student. */
    public function requireStudent(): self
    {
        return $this->isAdmin() ? throw new HttpException(403, 'ADMIN_READ_ONLY', 'The administrator account does not take quizzes or rate them.') : $this;
    }
}
