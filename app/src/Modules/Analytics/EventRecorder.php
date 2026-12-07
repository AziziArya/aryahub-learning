<?php
declare(strict_types=1);

namespace AryaHub\Modules\Analytics;

use AryaHub\Core\Clock;
use AryaHub\Database\Database;
use AryaHub\Core\Ids;
use AryaHub\Version;

/**
 * V1 taxonomy (platform.txt s.326). A closed list so a typo cannot fork a metric. Once shipped an event's meaning must
 * not change: add a new name instead.
 */
final class EventRecorder
{
    public const EVENTS = [
        'signup_completed', 'login_completed', 'logout_completed',
        'assignment_viewed', 'assignment_started', 'assignment_completed', 'exam_viewed', 'resource_viewed',
        'quiz_viewed', 'quiz_started', 'question_answered', 'quiz_submitted', 'quiz_abandoned', 'quiz_reviewed',
        'task_created', 'task_completed', 'note_created', 'goal_created', 'focus_started', 'focus_completed',
        'community_quiz_created', 'community_quiz_published', 'community_quiz_attempted', 'challenge_started', 'challenge_completed',
        'badge_awarded', 'xp_awarded', 'streak_updated',
        'feedback_submitted', 'content_reported',
        'review_answered',
    ];

    public function __construct(private readonly Database $db) {}

    /**
     * Call inside the same transaction as the state change it describes. With an idempotency key a retry is ignored.
     * @param array<string, mixed> $meta
     */
    public function record(?string $userId, string $name, ?string $sessionId = null, ?string $entityType = null, ?string $entityId = null, array $meta = [], ?string $idempotencyKey = null, string $source = 'server'): void
    {
        if (!in_array($name, self::EVENTS, true)) {
            throw new \LogicException("Unknown analytics event '$name'. Add it to the taxonomy deliberately.");
        }
        $id = Ids::uuidv7();
        $this->db->exec(
            'INSERT INTO analytics_events (id, user_id, session_id, event_name, occurred_at, entity_type, entity_id, metadata, source, application_version, idempotency_key)
             VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id = id',
            [$id, $userId, $sessionId, $name, Clock::db(), $entityType, $entityId, $meta === [] ? '{}' : json_encode($meta, JSON_THROW_ON_ERROR), $source, Version::APP, $idempotencyKey],
        );
    }
}
