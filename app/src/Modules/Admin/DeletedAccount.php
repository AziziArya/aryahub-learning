<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

/**
 * What stays of a deleted student when other people's data still depends on them (RESTRICT foreign keys: a published quiz, official
 * content of a former admin). The account row is anonymised in place: name "حساب حذف‌شده", a unique e-mail on the reserved ".invalid"
 * domain, an unusable password hash, status disabled, a fresh analytics id. It can never sign in, never appears in leaderboards,
 * exports or the admin user list, and the admin API answers 404 for it. When nothing depends on the account, the row is deleted.
 * Nothing else is rewritten (frozen quiz versions keep their created_by, so no trigger is touched).
 */
final class DeletedAccount
{
    public const DOMAIN = 'aryahub.invalid';
    /** Not a bcrypt/argon hash: password_verify() is false for every input. */
    public const PASSWORD_HASH = '!';
    /** SQL condition for "this e-mail is not a deleted account's"; the column may be qualified. */
    public static function notDeleted(string $column = 'email'): string { return "$column NOT LIKE '%@" . self::DOMAIN . "'"; }
    public static function emailFor(string $userId): string { return 'deleted-' . $userId . '@' . self::DOMAIN; }
    public static function isDeletedEmail(string $email): bool { return str_ends_with(strtolower($email), '@' . self::DOMAIN); }
}
