<?php
declare(strict_types=1);

namespace AryaHub\Modules\Auth;

/**
 * The full name asked at registration ("first name and last name", e.g. آریا عزیزی). Kept in users.display_name: there is no
 * separate column, so no migration. The name is personal data: it is shown to the account owner and to admins by design, and
 * never goes into exports, analytics events or the audit and security logs (pinned by FullNameTest).
 */
final class PersonName
{
    /** Longest name accepted, in characters (the same limit as the column and the profile update). */
    public const MAX = 60;

    /** Any run of whitespace becomes one space; control, invisible and bidi-mark characters are removed. The ZWNJ (U+200C) stays: Persian needs it. */
    public static function normalize(string $name): string
    {
        $s = preg_replace('/[\s\p{Z}]+/u', ' ', $name);
        if ($s === null) { return ''; }   // not valid UTF-8
        $s = preg_replace('/(?!\x{200C})[\p{Cc}\p{Cf}\p{Cs}\p{Co}\p{Cn}]/u', '', $s);
        return trim($s ?? '');
    }

    /** At least two words that contain a letter (first name and last name). Expects a normalized name. */
    public static function isFullName(string $normalized): bool
    {
        $words = 0;
        foreach (explode(' ', $normalized) as $w) {
            if (preg_match('/\p{L}/u', $w) === 1) { $words++; }
        }
        return $words >= 2;
    }
}
