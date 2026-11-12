<?php
declare(strict_types=1);

namespace AryaHub\Core;

/** Single source of "now" (always UTC) so tests can move time. Database values are 'Y-m-d H:i:s.v' UTC strings. */
final class Clock
{
    private static ?\DateTimeImmutable $fixed = null;

    public static function now(): \DateTimeImmutable
    {
        return self::$fixed ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function freeze(?\DateTimeImmutable $t): void { self::$fixed = $t; }

    public static function advance(string $modifier): void
    {
        self::$fixed = self::now()->modify($modifier);
    }

    public static function db(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? self::now())->format('Y-m-d H:i:s.v');
    }

    public static function plus(string $modifier, ?string $dbTime = null): string
    {
        $base = $dbTime === null ? self::now() : new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC'));
        return self::db($base->modify($modifier));
    }

    public static function iso(?string $dbTime): ?string
    {
        if ($dbTime === null) {
            return null;
        }
        return (new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Parses an ISO-8601 string (with or without offset) into the UTC database format, or null when invalid. */
    public static function parseIso(string $iso): ?string
    {
        try {
            $d = new \DateTimeImmutable($iso);
        } catch (\Exception) {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $iso)) { return null; }
        return self::db($d->setTimezone(new \DateTimeZone('UTC')));
    }

    /** Milliseconds since the epoch for the current (possibly frozen) time. */
    public static function nowMs(): int { return self::msOf(self::now()); }

    /** Milliseconds since the epoch for a database time string (millisecond precision is preserved). */
    public static function ms(string $dbTime): int { return self::msOf(new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC'))); }

    private static function msOf(\DateTimeImmutable $d): int { return (int) $d->format('U') * 1000 + (int) $d->format('v'); }

    public static function ts(string $dbTime): int
    {
        return (new \DateTimeImmutable($dbTime, new \DateTimeZone('UTC')))->getTimestamp();
    }
}
