<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

/** Every XP amount and cap lives here (overridable in config 'xp'); nothing else hard-codes a reward. */
final class XpRules
{
    public const DEFAULTS = [
        'quiz_first_base' => 10, 'quiz_improvement_step' => 10, 'quiz_daily_cap' => 120,
        'assignment_completed' => 15, 'assignment_daily_cap' => 60,
        'task_completed' => 3, 'task_daily_cap' => 15,
        'focus_per_5min' => 1, 'focus_max_per_session' => 10, 'focus_daily_cap' => 30, 'focus_min_seconds' => 300,
        'study_mission' => 10,
        'creator_approved' => 20, 'creator_completion' => 2, 'creator_rating' => 2, 'creator_daily_cap' => 40,
    ];

    /** @var array<string, int> */
    private array $v;

    /** @param array<string, int> $override */
    public function __construct(array $override = []) { $this->v = array_intersect_key(array_map('intval', $override), self::DEFAULTS) + self::DEFAULTS; }

    public function get(string $k): int { return $this->v[$k]; }

    /** Level n starts at 50*(n-1)^2 XP (1: 0, 2: 50, 3: 200, 4: 450 ...). */
    public static function level(int $xp): int { return 1 + (int) floor(sqrt(max(0, $xp) / 50)); }

    public static function floorOf(int $level): int { return 50 * ($level - 1) ** 2; }
}
