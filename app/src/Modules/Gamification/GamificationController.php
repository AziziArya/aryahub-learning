<?php
declare(strict_types=1);

namespace AryaHub\Modules\Gamification;

use AryaHub\Http\ApiController;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

/** Read-only for students (plus joining a challenge). XP, badges and progress can only change through server-side events. */
final class GamificationController extends ApiController
{
    public function __construct(private readonly Gamification $gam, private readonly LeaderboardService $board, private readonly ChallengeService $challenges) {}

    public function overview(Request $r): Response
    {
        $uid = $this->me($r)->userId;
        return Response::json(['gamification' => $this->gam->profile($uid) + ['recentXp' => $this->gam->xp->history($uid, 1, 10)['items']]]);
    }

    public function badges(Request $r): Response { return Response::json(['badges' => $this->gam->badges->list($this->me($r)->userId)]); }

    public function xpHistory(Request $r): Response
    {
        $q = Validator::query($r->query, self::PAGE);
        [$page, $size] = self::paging($q);
        $h = $this->gam->xp->history($this->me($r)->userId, $page, $size);
        return Response::json(['xp' => $h['items'], 'total' => $h['total'], 'page' => $page, 'pageSize' => $size]);
    }

    public function leaderboard(Request $r): Response
    {
        $q = Validator::query($r->query, ['period' => ['type' => 'string', 'enum' => ['week', 'all']]]);
        return Response::json(['leaderboard' => $this->board->xp($this->me($r)->userId, $q['period'] ?? 'week', $this->me($r)->isAdmin())]);
    }

    public function creators(Request $r): Response { return Response::json(['leaderboard' => $this->board->creators($this->me($r)->userId, $this->me($r)->isAdmin())]); }

    public function listChallenges(Request $r): Response { return Response::json(['challenges' => $this->challenges->listFor($this->me($r)->userId)]); }
    public function showChallenge(Request $r, array $p): Response { return Response::json(['challenge' => $this->challenges->detail($this->me($r)->userId, self::id($p))]); }
    public function joinChallenge(Request $r, array $p): Response { return Response::json(['challenge' => $this->challenges->join($this->me($r)->userId, self::id($p))]); }

    // ---- admin (auth=admin at the route) ----
    private static function rules(bool $create): array
    {
        $req = $create ? ['required' => true] : [];
        return ['title' => ['type' => 'string', 'trim' => true, 'min' => 1, 'max' => 200] + $req, 'description' => ['type' => 'string', 'max' => 2000, 'nullable' => true],
            'type' => ['type' => 'string', 'enum' => ChallengeService::TYPES] + $req, 'target' => ['type' => 'int', 'min' => 1, 'max' => 10000] + $req,
            'config' => ['type' => 'any'], 'startAt' => ['type' => 'string', 'max' => 40] + $req, 'endAt' => ['type' => 'string', 'max' => 40] + $req,
            'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'ended', 'archived']], 'rewardXp' => ['type' => 'int', 'min' => 0, 'max' => 500]];
    }

    /** @param array<string, mixed> $in */
    private static function checkConfig(array $in): void
    {
        if (!array_key_exists('config', $in)) { return; }
        $c = $in['config'];
        if (!is_array($c) || ($c !== [] && array_is_list($c)) || array_diff(array_keys($c), ['minPercentage']) !== [] || (isset($c['minPercentage']) && (!is_numeric($c['minPercentage']) || $c['minPercentage'] < 0 || $c['minPercentage'] > 100))) {
            throw \AryaHub\Http\HttpException::validation([['field' => 'config', 'message' => 'Only {"minPercentage": 0-100} is supported.']]);
        }
    }

    public function adminList(Request $r): Response { return Response::json(['challenges' => $this->challenges->adminList()]); }

    public function adminCreate(Request $r): Response
    {
        $in = Validator::validate($r->json(), self::rules(true)); self::checkConfig($in);
        return Response::json(['challenge' => $this->challenges->create($this->me($r)->userId, $in)], 201);
    }

    public function adminUpdate(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), self::rules(false)); self::checkConfig($in);
        return Response::json(['challenge' => $this->challenges->update($this->me($r)->userId, self::id($p), $in)]);
    }

    public function adminBadges(Request $r): Response { return Response::json(['badges' => $this->gam->badges->adminList()]); }
}
