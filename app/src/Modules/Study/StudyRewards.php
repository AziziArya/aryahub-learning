<?php
declare(strict_types=1);

namespace AryaHub\Modules\Study;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Gamification\XpRules;
use AryaHub\Modules\Gamification\XpService;

/**
 * Daily missions and the looks that open with the existing XP level. Missions are read from the timer's rows and paid into
 * the same XP ledger, once per mission and Tehran day, so their own daily limit is the sum of the three (30 by default).
 * The server only knows that the timer ran, not that anyone studied.
 */
final class StudyRewards
{
    /** setting => value => level that opens it; everything not listed is free */
    public const LOCKS = [
        'face' => ['analog' => 2, 'ring' => 3],
        'scene' => ['cafe' => 2, 'library' => 3, 'forest' => 4, 'city' => 5],
        'plant' => ['cypress' => 2, 'pomegranate' => 4],
    ];
    private const ROUND_SECONDS = 1200;

    public function __construct(private readonly Database $db, private readonly XpService $xp, private readonly XpRules $rules) {}

    /** @return array{xp: int, level: int, levelStartsAt: int, nextLevelAt: int} */
    public function level(string $uid): array
    {
        $total = $this->xp->total($uid);
        $level = XpRules::level($total);
        return ['xp' => $total, 'level' => $level, 'levelStartsAt' => XpRules::floorOf($level), 'nextLevelAt' => XpRules::floorOf($level + 1)];
    }

    /** Refuses a newly chosen look above the student's level. @param array<string, mixed> $changes @param array<string, mixed> $current */
    public function assertOpen(string $uid, array $changes, array $current): void
    {
        $level = null;
        foreach (self::LOCKS as $key => $locks) {
            $value = $changes[$key] ?? null;
            if ($value === null || $value === $current[$key] || !isset($locks[$value])) { continue; }
            $level ??= $this->level($uid)['level'];
            if ($level < $locks[$value]) { throw HttpException::conflict('REWARD_LOCKED', "This choice opens at level {$locks[$value]}."); }
        }
    }

    /**
     * Today's missions; a finished one is paid here, on the server's own numbers.
     * @return list<array{id: string, have: int, need: int, done: bool, xp: int}>
     */
    public function missions(string $uid, bool $withIntention): array
    {
        $zone = new \DateTimeZone(StudyStats::ZONE);
        $start = Clock::now()->setTimezone($zone)->setTime(0, 0);
        $day = $start->format('Y-m-d');
        $since = Clock::db($start->setTimezone(new \DateTimeZone('UTC')));
        $sql = "SELECT COALESCE(SUM(focus_seconds), 0) AS seconds, COALESCE(SUM(status = 'completed' AND focus_seconds >= ?), 0) AS rounds FROM focus_sessions
                WHERE user_id = ? AND status IN ('completed','interrupted') AND timer_type NOT IN ('short_break','long_break') AND started_at >= ?";
        $row = $this->db->one($sql, [self::ROUND_SECONDS, $uid, $since]);
        $goals = [['minutes', intdiv((int) $row['seconds'], 60), StudyStats::STREAK_MINUTES], ['rounds', (int) $row['rounds'], 2]];
        if ($withIntention) {
            $goals[] = ['intention', (int) $this->db->value("SELECT COUNT(*) FROM study_sessions s JOIN focus_sessions f ON f.id = s.focus_session_id
                WHERE s.user_id = ? AND s.intention IS NOT NULL AND f.status = 'completed' AND f.focus_seconds >= ? AND f.started_at >= ?", [$uid, self::ROUND_SECONDS, $since]), 1];
        }
        $amount = $this->rules->get('study_mission');
        return array_map(function (array $goal) use ($uid, $day, $amount): array {
            [$id, $have, $need] = $goal;
            $done = $have >= $need;
            if ($done) { $this->xp->award($uid, $amount, 'study_mission', $id, 'study_mission', "study_mission:$uid:$day:$id"); }
            return ['id' => $id, 'have' => min($have, $need), 'need' => $need, 'done' => $done, 'xp' => $amount];
        }, $goals);
    }

    /** @return array<string, mixed> everything the progress and statistics panels show */
    public function progress(string $uid, bool $withIntention): array
    {
        $missions = $this->missions($uid, $withIntention);
        $rows = $this->db->all("SELECT started_at, focus_seconds FROM focus_sessions WHERE user_id = ? AND status IN ('completed','interrupted') AND timer_type NOT IN ('short_break','long_break') AND started_at >= ?", [$uid, Clock::plus('-400 days')]);
        $today = Clock::now()->setTimezone(new \DateTimeZone(StudyStats::ZONE))->format('Y-m-d');
        $days = StudyStats::days($rows);
        return ['level' => $this->level($uid), 'missions' => $missions, 'streak' => StudyStats::streak($days, $today) + ['needMinutes' => StudyStats::STREAK_MINUTES],
            'week' => StudyStats::week($days, $today), 'year' => StudyStats::year($days, $today), 'bestHour' => StudyStats::bestHour($rows, $today)];
    }
}
