<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

/**
 * The one placeholder account ("حساب حذف‌شده") that takes over what a deleted student made and other people still use
 * (published quizzes, which are archived). It is a disabled student with an unusable password and an e-mail on a reserved
 * ".invalid" domain, so it can never sign in, never appears in leaderboards, exports or the admin user list, and the admin API
 * answers 404 for it.
 */
final class DeletedAccount
{
    public const EMAIL = 'deleted-account@aryahub.invalid';
    /** Not a bcrypt/argon hash: password_verify() is false for every input. */
    public const PASSWORD_HASH = '!';
}
