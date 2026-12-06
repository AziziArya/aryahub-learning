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
    /** The name of the placeholder account that takes over what a deleted account made and others still use (never shortened). */
    public const DELETED = "حساب حذف\u{200C}شده";

    /** Validator rule of a person's name (registration, profile, admin edit); normalize the value first. @return array<string, mixed> */
    public static function rule(): array
    {
        return ['type' => 'string', 'trim' => true, 'min' => 1, 'max' => self::MAX, 'regex' => '/^(?:[^\p{C}]|\x{200C})+$/u', 'message' => 'Contains invalid characters.'];
    }

    /** Any run of whitespace becomes one space; control, invisible and bidi-mark characters are removed. The ZWNJ (U+200C) stays: Persian needs it. */
    public static function normalize(string $name): string
    {
        $s = preg_replace('/[\s\p{Z}]+/u', ' ', $name);
        if ($s === null) { return ''; }   // not valid UTF-8
        $s = preg_replace('/(?!\x{200C})[\p{Cc}\p{Cf}\p{Cs}\p{Co}\p{Cn}]/u', '', $s);
        return trim($s ?? '');
    }

    /**
     * What other students see: the first name(s) and the first letter of the last name with a dot ("آریا ع."). A one-word name
     * (accounts from before the full-name rule) and a last word without a letter are shown as they are.
     */
    public static function forOthers(string $name): string
    {
        $words = explode(' ', self::normalize($name));
        if (count($words) < 2 || $name === self::DELETED) { return $name; }
        $last = array_pop($words);
        if (preg_match('/\p{L}\p{M}*/u', $last, $m) !== 1) { return $name; }   // the ZWNJ and marks before the first letter are skipped
        return implode(' ', $words) . ' ' . $m[0] . '.';
    }

    /** The name as one viewer may see it: in full for the owner and for admins, shortened for everybody else. */
    public static function forViewer(?string $name, bool $full): ?string
    {
        return $name === null || $full ? $name : self::forOthers($name);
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
