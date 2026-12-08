<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Modules\Auth\PersonName;

/**
 * Transparent, single-metric rankings: XP earned in the period (ties share a rank), and creator score (distinct OTHER students who
 * seriously completed your approved quizzes; not "number of quizzes"). Only display name, level, XP and score are exposed; students who
 * switch off `showOnLeaderboard` disappear from everyone else's view but still see their own rank. Only student accounts are ranked or
 * counted; the administrator's points and attempts stay stored but take no part.
 */
final class LeaderboardService
{
    public const FORMULA_XP = 'Total XP earned in the period. Students with the same XP share a rank.';
    public const FORMULA_CREATORS = 'Distinct other students who answered at least half the questions of your approved quizzes.';

    public function __construct(private readonly Database $db) {}

    /** @return array<string, mixed> */
    public function xp(string $me, string $period, bool $viewerIsAdmin = false): array
    {
        $since = $period === 'week' ? Clock::plus('-7 days') : '1970-01-01 00:00:00.000';
        $rows = $this->db->all("SELECT u.id, u.display_name, SUM(x.amount) AS xp, (SELECT COALESCE(SUM(t.amount), 0) FROM xp_events t WHERE t.user_id = u.id) AS total, p.show_on_leaderboard AS visible
            FROM xp_events x JOIN users u ON u.id = x.user_id JOIN user_preferences p ON p.user_id = u.id
            WHERE x.created_at >= ? AND u.account_status = 'active' AND u.role = 'student' AND (p.show_on_leaderboard = 1 OR u.id = ?)
            GROUP BY u.id, u.display_name, p.show_on_leaderboard HAVING xp > 0 ORDER BY xp DESC, MIN(x.created_at), u.id LIMIT 1000", [$since, $me]);
        $entries = []; $meRow = null;
        foreach ($rows as $r) {
            $rank = 1 + count(array_filter($rows, static fn(array $o): bool => (int) $o['xp'] > (int) $r['xp'] && ((int) $o['visible'] === 1 || $o['id'] === $r['id'])));
            $e = ['rank' => $rank, 'displayName' => PersonName::forViewer($r['display_name'], $viewerIsAdmin || $r['id'] === $me), 'level' => XpRules::level((int) $r['total']), 'xp' => (int) $r['xp'], 'isMe' => $r['id'] === $me];
            if ($e['isMe']) { $meRow = $e + ['hidden' => (int) $r['visible'] === 0]; }
            if (count($entries) < 20 && ((int) $r['visible'] === 1)) { $entries[] = $e; }
        }
        return ['period' => $period, 'formula' => self::FORMULA_XP, 'entries' => $entries, 'me' => $meRow ?? ['rank' => null, 'xp' => 0, 'hidden' => false, 'isMe' => true]];
    }

    /** @return array<string, mixed> */
    public function creators(?string $me = null, bool $viewerIsAdmin = false): array
    {
        $rows = $this->db->all("SELECT u.id, u.display_name, COUNT(DISTINCT a.user_id) AS completers, COUNT(DISTINCT z.id) AS quizzes,
                (SELECT ROUND(AVG(r.rating), 1) FROM quiz_ratings r JOIN quizzes z2 ON z2.id = r.quiz_id WHERE z2.created_by = u.id AND z2.quiz_type = 'community' AND r.user_id IN (SELECT id FROM users WHERE role = 'student')) AS rating
            FROM quizzes z JOIN users u ON u.id = z.created_by JOIN user_preferences p ON p.user_id = u.id JOIN quiz_versions v ON v.quiz_id = z.id
            JOIN quiz_attempts a ON a.quiz_version_id = v.id AND a.status = 'submitted' AND a.user_id <> z.created_by AND a.user_id IN (SELECT id FROM users WHERE role = 'student') AND a.correct_count + a.incorrect_count > 0 AND (a.correct_count + a.incorrect_count) * 2 >= a.correct_count + a.incorrect_count + a.unanswered_count
            WHERE z.quiz_type = 'community' AND z.status = 'published' AND z.visibility = 'public' AND u.account_status = 'active' AND u.role = 'student' AND p.show_on_leaderboard = 1
            GROUP BY u.id, u.display_name ORDER BY completers DESC, rating DESC, u.id LIMIT 20");
        $rank = 0; $prev = null; $i = 0; $out = [];
        foreach ($rows as $r) { $i++; if ($prev !== (int) $r['completers']) { $rank = $i; $prev = (int) $r['completers']; }
            $out[] = ['rank' => $rank, 'creatorId' => $r['id'], 'displayName' => PersonName::forViewer($r['display_name'], $viewerIsAdmin || $r['id'] === $me), 'creatorScore' => (int) $r['completers'], 'publishedQuizzes' => (int) $r['quizzes'], 'averageRating' => $r['rating'] === null ? null : (float) $r['rating']]; }
        return ['formula' => self::FORMULA_CREATORS, 'entries' => $out];
    }
}
