<?php
declare(strict_types=1);

namespace AryaHub\Modules\Workspace;

use AryaHub\Core\Ids;
use AryaHub\Database\Database;
use AryaHub\Http\HttpException;
use AryaHub\Modules\Academic\AcademicService;

/** Resolves the learning object a task/note/focus session points at, only if THIS user may see it (or owns it, for tasks/goals). */
final class SourceGuard
{
    public function __construct(private readonly Database $db) {}

    /** @return array{title: string, due: ?string} */
    public function resolve(string $userId, string $type, string $id, string $field = 'sourceId'): array
    {
        $bad = static fn(): HttpException => HttpException::validation([['field' => $field, 'message' => 'Unknown or unavailable item.']]);
        if (!Ids::isUuid($id)) { throw $bad(); }
        $row = match ($type) {
            'assignment' => $this->db->one('SELECT t.title, t.due_at AS due FROM assignments t WHERE t.id = ? AND ' . AcademicService::visible('t'), [$id, $userId]),
            'exam' => $this->db->one('SELECT e.title, e.exam_at AS due FROM exams e WHERE e.id = ? AND ' . AcademicService::visible('e'), [$id, $userId]),
            'resource' => $this->db->one('SELECT r.title, NULL AS due FROM resources r WHERE r.id = ? AND ' . AcademicService::visible('r'), [$id, $userId]),
            'quiz' => $this->db->one("SELECT title, NULL AS due FROM quizzes WHERE id = ? AND ((status = 'published' AND current_version_id IS NOT NULL AND (quiz_type = 'official' OR visibility = 'public')) OR created_by = ?)", [$id, $userId]),
            'task' => $this->db->one('SELECT title, due_at AS due FROM tasks WHERE id = ? AND user_id = ?', [$id, $userId]),
            'goal' => $this->db->one('SELECT title, end_at AS due FROM goals WHERE id = ? AND user_id = ?', [$id, $userId]),
            default => null,
        };
        return $row === null ? throw $bad() : ['title' => (string) $row['title'], 'due' => $row['due']];
    }
}
