<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Http\ApiController;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

/** Student-only (auth=user). Every service call is scoped to the caller's id from the session, never from the request. */
final class WorkspaceController extends ApiController
{
    private const SRC = ['assignment', 'exam', 'quiz', 'resource', 'goal', 'manual'];

    public function __construct(private readonly TaskService $tasks, private readonly NoteService $notes, private readonly GoalService $goals, private readonly FocusService $focus, private readonly ProgressService $progress, private readonly PlannerService $planner) {}

    private static function text(int $max, bool $nullable = false, bool $trim = true): array { return ['type' => 'string', 'trim' => $trim, 'min' => 1, 'max' => $max] + ($nullable ? ['nullable' => true] : []); }

    // ---- tasks ----
    public function listTasks(Request $r): Response
    {
        $q = Validator::query($r->query, self::PAGE + ['status' => ['type' => 'string', 'enum' => ['open', 'pending', 'in_progress', 'completed', 'cancelled']], 'due' => ['type' => 'string', 'enum' => ['overdue', 'week']], 'sourceType' => ['type' => 'string', 'enum' => self::SRC],
            'q' => ['type' => 'string', 'max' => 100], 'priority' => ['type' => 'string', 'enum' => ['low', 'normal', 'high']], 'subjectId' => ['type' => 'string', 'uuid' => true], 'important' => ['type' => 'string', 'enum' => ['true']]]);
        [$page, $size] = self::paging($q);
        $res = $this->tasks->list($this->me($r)->userId, $q['status'] ?? null, $q['due'] ?? null, $q['sourceType'] ?? null, $page, $size, $q);
        return Response::json(['tasks' => $res['items'], 'total' => $res['total'], 'page' => $page, 'pageSize' => $size]);
    }

    public function createTask(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['title' => self::text(200) + ['required' => true], 'description' => ['type' => 'string', 'max' => 5000, 'nullable' => true], 'priority' => ['type' => 'string', 'enum' => ['low', 'normal', 'high']],
            'dueAt' => ['type' => 'string', 'max' => 40, 'nullable' => true], 'sourceType' => ['type' => 'string', 'enum' => self::SRC], 'sourceId' => ['type' => 'string', 'uuid' => true], 'plan' => ['type' => 'any']]);
        return Response::json(['task' => $this->tasks->create($this->me($r)->userId, $in)], 201);
    }

    public function taskFromSource(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['sourceType' => ['type' => 'string', 'required' => true, 'enum' => ['assignment', 'exam', 'quiz', 'resource']], 'sourceId' => ['type' => 'string', 'required' => true, 'uuid' => true]]);
        $res = $this->tasks->fromSource($this->me($r)->userId, $in['sourceType'], $in['sourceId']);
        return Response::json($res, $res['created'] ? 201 : 200);
    }

    public function updateTask(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['title' => self::text(200), 'description' => ['type' => 'string', 'max' => 5000, 'nullable' => true], 'priority' => ['type' => 'string', 'enum' => ['low', 'normal', 'high']],
            'dueAt' => ['type' => 'string', 'max' => 40, 'nullable' => true], 'status' => ['type' => 'string', 'enum' => ['pending', 'in_progress', 'completed', 'cancelled']], 'ifUpdatedAt' => ['type' => 'string', 'max' => 40], 'plan' => ['type' => 'any']]);
        return Response::json(['task' => $this->tasks->update($this->me($r)->userId, self::id($p), $in)]);
    }

    public function deleteTask(Request $r, array $p): Response { $this->tasks->delete($this->me($r)->userId, self::id($p)); return Response::noContent(); }

    // ---- planner ----
    public function planner(Request $r): Response
    {
        $q = Validator::query($r->query, ['from' => ['type' => 'string', 'required' => true], 'to' => ['type' => 'string', 'required' => true]]);
        return Response::json($this->planner->range($this->me($r)->userId, PlannerService::day($q['from'], 'from'), PlannerService::day($q['to'], 'to')));
    }

    public function plannerDraft(Request $r): Response { return Response::json(['items' => $this->planner->draft($this->me($r)->userId)]); }

    public function reminders(Request $r): Response { return Response::json($this->planner->reminders($this->me($r)->userId)); }

    public function plannerSettings(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['dailyMinutes' => ['type' => 'int', 'required' => true, 'min' => 15, 'max' => 960]]);
        $this->planner->setDailyMinutes($this->me($r)->userId, $in['dailyMinutes']);
        return Response::json(['dailyMinutes' => $in['dailyMinutes']]);
    }

    public function templates(Request $r): Response { return Response::json(['templates' => $this->planner->templates($this->me($r)->userId)]); }

    public function addTemplate(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['name' => self::text(100) + ['required' => true], 'items' => ['type' => 'any', 'required' => true]]);
        return Response::json(['template' => $this->planner->addTemplate($this->me($r)->userId, $in['name'], $in['items'])], 201);
    }

    public function deleteTemplate(Request $r, array $p): Response { $this->planner->deleteTemplate($this->me($r)->userId, self::id($p)); return Response::noContent(); }

    // ---- notes ----
    public function listNotes(Request $r): Response
    {
        $q = Validator::query($r->query, self::PAGE + ['q' => ['type' => 'string', 'max' => 100], 'archived' => ['type' => 'string', 'enum' => ['true', 'false']], 'subjectId' => ['type' => 'string', 'uuid' => true],
            'linkType' => ['type' => 'string', 'enum' => NoteService::LINK_TYPES], 'linkId' => ['type' => 'string', 'uuid' => true]]);
        [$page, $size] = self::paging($q);
        $res = $this->notes->list($this->me($r)->userId, $q['q'] ?? null, $q['archived'] ?? 'false', $q['subjectId'] ?? null, $q['linkType'] ?? null, $q['linkId'] ?? null, $page, $size);
        return Response::json(['notes' => $res['items'], 'total' => $res['total'], 'page' => $page, 'pageSize' => $size]);
    }

    public function createNote(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['title' => self::text(200) + ['required' => true], 'content' => ['type' => 'string', 'max' => 20000], 'subjectId' => ['type' => 'string', 'uuid' => true], 'links' => ['type' => 'any']]);
        return Response::json(['note' => $this->notes->create($this->me($r)->userId, $in)], 201);
    }

    public function getNote(Request $r, array $p): Response { return Response::json(['note' => $this->notes->get($this->me($r)->userId, self::id($p))]); }

    public function updateNote(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), ['title' => self::text(200), 'content' => ['type' => 'string', 'max' => 20000], 'subjectId' => ['type' => 'string', 'uuid' => true, 'nullable' => true], 'links' => ['type' => 'any'], 'archived' => ['type' => 'bool'], 'ifUpdatedAt' => ['type' => 'string', 'max' => 40]]);
        return Response::json(['note' => $this->notes->update($this->me($r)->userId, self::id($p), $in)]);
    }

    public function deleteNote(Request $r, array $p): Response { $this->notes->delete($this->me($r)->userId, self::id($p)); return Response::noContent(); }

    // ---- goals ----
    public function listGoals(Request $r): Response
    {
        $q = Validator::query($r->query, ['status' => ['type' => 'string', 'enum' => ['active', 'completed', 'cancelled', 'expired']]]);
        return Response::json(['goals' => $this->goals->list($this->me($r)->userId, $q['status'] ?? null)]);
    }

    private static function goalRules(bool $create): array
    {
        return ['title' => self::text(200) + ($create ? ['required' => true] : []), 'description' => ['type' => 'string', 'max' => 2000, 'nullable' => true], 'targetValue' => ['type' => 'any'] + ($create ? ['required' => true] : []), 'currentValue' => ['type' => 'any'],
            'unit' => ['type' => 'string', 'max' => 40, 'nullable' => true], 'startAt' => ['type' => 'any', 'nullable' => true], 'endAt' => ['type' => 'any', 'nullable' => true]];
    }

    public function createGoal(Request $r): Response { return Response::json(['goal' => $this->goals->create($this->me($r)->userId, Validator::validate($r->json(), self::goalRules(true)))], 201); }

    public function updateGoal(Request $r, array $p): Response
    {
        $in = Validator::validate($r->json(), self::goalRules(false) + ['status' => ['type' => 'string', 'enum' => ['active', 'completed', 'cancelled']]]);
        return Response::json(['goal' => $this->goals->update($this->me($r)->userId, self::id($p), $in)]);
    }

    public function deleteGoal(Request $r, array $p): Response { $this->goals->delete($this->me($r)->userId, self::id($p)); return Response::noContent(); }

    // ---- focus ----
    public function startFocus(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['timerType' => ['type' => 'string', 'required' => true, 'enum' => ['focus_25', 'focus_50', 'short_break', 'long_break', 'custom']], 'plannedMinutes' => ['type' => 'int'],
            'taskId' => ['type' => 'string', 'uuid' => true], 'quizId' => ['type' => 'string', 'uuid' => true], 'assignmentId' => ['type' => 'string', 'uuid' => true], 'resourceId' => ['type' => 'string', 'uuid' => true], 'goalId' => ['type' => 'string', 'uuid' => true]]);
        return Response::json(['session' => $this->focus->start($this->me($r)->userId, $in)], 201);
    }

    public function currentFocus(Request $r): Response { return Response::json(['session' => $this->focus->current($this->me($r)->userId)]); }

    public function focusAction(string $action): \Closure
    {
        return fn(Request $r, array $p): Response => Response::json(['session' => $this->focus->act($this->me($r)->userId, self::id($p), $action)]);
    }

    public function focusHistory(Request $r): Response
    {
        $q = Validator::query($r->query, self::PAGE);
        [$page, $size] = self::paging($q);
        $res = $this->focus->history($this->me($r)->userId, $page, $size);
        return Response::json(['sessions' => $res['items'], 'total' => $res['total'], 'page' => $page, 'pageSize' => $size]);
    }

    // ---- progress ----
    public function progress(Request $r): Response
    {
        $q = Validator::query($r->query, ['days' => ['type' => 'int', 'min' => 1, 'max' => 90]]);
        return Response::json(['progress' => $this->progress->summary($this->me($r)->userId, $q['days'] ?? 7)]);
    }
}
