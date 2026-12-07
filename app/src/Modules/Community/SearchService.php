<?php
declare(strict_types=1);

namespace AryaHub\Modules\Community;

use AryaHub\Database\Database;
use AryaHub\Modules\Academic\AcademicService;

/** One search box over what this person may open: visible quizzes and resources, and only their own notes and tasks. Nothing is recorded. */
final class SearchService
{
    public function __construct(private readonly Database $db) {}

    /** @return array<string, list<array<string, mixed>>> */
    public function search(string $uid, string $text): array
    {
        $like = '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $m = "LIKE ? ESCAPE '!'";
        return [
            'quizzes' => $this->db->all("SELECT z.id, z.title FROM quizzes z WHERE z.status = 'published' AND z.current_version_id IS NOT NULL AND (z.quiz_type = 'official' OR z.visibility = 'public' OR z.created_by = ?) AND (z.title $m OR z.description $m) ORDER BY z.published_at DESC, z.id LIMIT 10", [$uid, $like, $like]),
            'notes' => $this->db->all("SELECT id, title FROM notes WHERE user_id = ? AND archived_at IS NULL AND (title $m OR content $m) ORDER BY updated_at DESC, id LIMIT 10", [$uid, $like, $like]),
            'resources' => $this->db->all('SELECT r.id, r.title FROM resources r WHERE ' . AcademicService::visible('r') . " AND (r.title $m OR r.description $m) ORDER BY r.updated_at DESC, r.id LIMIT 10", [$uid, $like, $like]),
            'tasks' => $this->db->all("SELECT id, title, status FROM tasks WHERE user_id = ? AND (title $m OR description $m) ORDER BY updated_at DESC, id LIMIT 10", [$uid, $like, $like]),
        ];
    }
}
