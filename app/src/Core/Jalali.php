<?php
declare(strict_types=1);

namespace AryaHub\Core;

/** Jalali to Gregorian (the common 33-year arithmetic, valid for the years accepted here: 1300-1499) and Tehran wall clock to UTC. */
final class Jalali
{
    /** @return array{int, int, int} Gregorian year, month, day */
    private static function convert(int $jy, int $jm, int $jd): array
    {
        $jy += 1595;
        $days = -355668 + 365 * $jy + intdiv($jy, 33) * 8 + intdiv($jy % 33 + 3, 4) + $jd + ($jm < 7 ? ($jm - 1) * 31 : ($jm - 7) * 30 + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $gy += 100 * intdiv(--$days, 36524);
            $days %= 36524;
            if ($days >= 365) { $days++; }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $leap = ($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0;
        $lengths = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gm = 0;
        while ($gm < 11 && $gd > $lengths[$gm]) { $gd -= $lengths[$gm]; $gm++; }
        return [$gy, $gm + 1, $gd];
    }

    /** @return array{int, int, int}|null null when the Jalali day does not exist */
    public static function toGregorian(int $jy, int $jm, int $jd): ?array
    {
        if ($jm < 1 || $jm > 12 || $jd < 1 || $jd > ($jm <= 6 ? 31 : 30)) { return null; }
        $g = self::convert($jy, $jm, $jd);
        // 30 Esfand exists only in a leap year: otherwise it lands on the next year's first day.
        return $jm === 12 && $jd === 30 && $g === self::convert($jy + 1, 1, 1) ? null : $g;
    }

    public static function latinDigits(string $s): string
    {
        return strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    /**
     * "1405/09/20" or "2026-12-11", optionally followed by "HH:MM"; read as Tehran time.
     * @return string|null the UTC database value; null when the date or time is not valid
     */
    public static function tehranToDb(string $date, string $time = '', string $defaultTime = '00:00'): ?string
    {
        $date = trim(self::latinDigits($date));
        $time = trim(self::latinDigits($time));
        if (!preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})(?:[ T]+(\d{1,2}:\d{2})(?::\d{2})?)?$#', $date, $m)) { return null; }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($time === '') { $time = $m[4] ?? $defaultTime; }
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $time, $t) || (int) $t[1] > 23 || (int) $t[2] > 59) { return null; }
        if ($y >= 1300 && $y <= 1499) {
            $g = self::toGregorian($y, $mo, $d);
            if ($g === null) { return null; }
            [$y, $mo, $d] = $g;
        } elseif ($y < 1900 || $y > 2200 || !checkdate($mo, $d, $y)) {
            return null;
        }
        $local = new \DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00', $y, $mo, $d, (int) $t[1], (int) $t[2]), new \DateTimeZone('Asia/Tehran'));
        return Clock::db($local->setTimezone(new \DateTimeZone('UTC')));
    }
}
