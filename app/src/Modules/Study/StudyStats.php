<?php
declare(strict_types=1);

namespace AryaHub\Modules\Study;

/**
 * Pure arithmetic over the timer's own rows: the shielded study streak, the week, the year's map and the best hour.
 * Nothing here is stored. A session belongs to the Tehran day and hour it started in; weeks start on Saturday.
 */
final class StudyStats
{
    public const ZONE = 'Asia/Tehran';
    public const STREAK_MINUTES = 25;
    private const HOUR_DAYS = 90;
    private const HOUR_MIN_SESSIONS = 3;

    /** @param list<array{started_at: string, focus_seconds: int|string}> $rows @return array<string, int> Tehran day => studied seconds */
    public static function days(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $day = self::local($r['started_at'])->format('Y-m-d');
            $out[$day] = ($out[$day] ?? 0) + (int) $r['focus_seconds'];
        }
        return $out;
    }

    /**
     * A day counts with STREAK_MINUTES. One missed day per week is covered by the shield: the streak survives but does not grow.
     * Today never breaks anything while it is still running.
     * @param array<string, int> $days @return array{days: int, best: int, todayDone: bool, shieldLeft: bool, shielded: list<string>}
     */
    public static function streak(array $days, string $today): array
    {
        $done = array_keys(array_filter($days, static fn(int $s): bool => $s >= self::STREAK_MINUTES * 60));
        sort($done);
        $current = 0; $best = 0; $used = []; $shielded = [];
        if ($done !== [] && $done[0] <= $today) {
            $set = array_flip($done);
            for ($d = new \DateTimeImmutable($done[0]); ($key = $d->format('Y-m-d')) <= $today; $d = $d->modify('+1 day')) {
                if (isset($set[$key])) { $best = max($best, ++$current); continue; }
                if ($key === $today) { break; }
                $week = self::weekStart($key);
                if ($current > 0 && !isset($used[$week])) { $used[$week] = true; $shielded[] = $key; continue; }
                $current = 0;
            }
        }
        return ['days' => $current, 'best' => $best, 'todayDone' => ($days[$today] ?? 0) >= self::STREAK_MINUTES * 60,
            'shieldLeft' => !isset($used[self::weekStart($today)]), 'shielded' => array_slice($shielded, -10)];
    }

    public static function weekStart(string $day): string
    {
        $d = new \DateTimeImmutable($day);
        return $d->modify('-' . (((int) $d->format('w') + 1) % 7) . ' days')->format('Y-m-d');
    }

    /** @param array<string, int> $days @return array{start: string, days: list<array{date: string, minutes: int}>, minutes: int, previousMinutes: int} */
    public static function week(array $days, string $today): array
    {
        $start = new \DateTimeImmutable(self::weekStart($today));
        $list = []; $total = 0; $previous = 0;
        for ($i = 0; $i < 7; $i++) {
            $key = $start->modify("+$i days")->format('Y-m-d');
            $seconds = $days[$key] ?? 0;
            $total += $seconds;
            $previous += $days[$start->modify('+' . ($i - 7) . ' days')->format('Y-m-d')] ?? 0;
            $list[] = ['date' => $key, 'minutes' => intdiv($seconds, 60)];
        }
        return ['start' => $start->format('Y-m-d'), 'days' => $list, 'minutes' => intdiv($total, 60), 'previousMinutes' => intdiv($previous, 60)];
    }

    /** The last 53 weeks, only days with at least a minute. @param array<string, int> $days @return array{from: string, to: string, minutes: array<string, int>} */
    public static function year(array $days, string $today): array
    {
        $from = (new \DateTimeImmutable(self::weekStart($today)))->modify('-52 weeks')->format('Y-m-d');
        $minutes = [];
        foreach ($days as $day => $seconds) { if ($day >= $from && $day <= $today && $seconds >= 60) { $minutes[$day] = intdiv($seconds, 60); } }
        ksort($minutes);
        return ['from' => $from, 'to' => $today, 'minutes' => $minutes];
    }

    /** The hour of the day with the most studied time in the last 90 days; null until there are a few sessions to compare. */
    public static function bestHour(array $rows, string $today): ?int
    {
        $from = (new \DateTimeImmutable($today))->modify('-' . self::HOUR_DAYS . ' days')->format('Y-m-d');
        $hours = []; $sessions = 0;
        foreach ($rows as $r) {
            $at = self::local($r['started_at']);
            if ($at->format('Y-m-d') < $from || (int) $r['focus_seconds'] < 60) { continue; }
            $h = (int) $at->format('G');
            $hours[$h] = ($hours[$h] ?? 0) + (int) $r['focus_seconds'];
            $sessions++;
        }
        if ($sessions < self::HOUR_MIN_SESSIONS) { return null; }
        arsort($hours);
        return array_key_first($hours);
    }

    private static function local(string $utc): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(self::ZONE));
    }
}
