/**
 * V1 analytics event taxonomy (platform.txt s.326). Names are a closed list so a typo cannot silently
 * fork a metric. Once an event ships its meaning must not change (s.327): add a new name instead.
 */
export const ANALYTICS_EVENTS = [
  'signup_completed', 'login_completed', 'logout_completed',
  'assignment_viewed', 'assignment_started', 'assignment_completed', 'exam_viewed', 'resource_viewed',
  'quiz_viewed', 'quiz_started', 'question_answered', 'quiz_submitted', 'quiz_abandoned', 'quiz_reviewed',
  'task_created', 'task_completed', 'note_created', 'goal_created', 'focus_started', 'focus_completed',
  'community_quiz_created', 'community_quiz_published', 'community_quiz_attempted', 'challenge_started', 'challenge_completed',
  'badge_awarded', 'xp_awarded', 'streak_updated',
  'feedback_submitted', 'content_reported',
] as const;

export type AnalyticsEventName = (typeof ANALYTICS_EVENTS)[number];
