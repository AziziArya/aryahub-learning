<?php
declare(strict_types=1);

namespace AryaHub;

use AryaHub\Core\Config;
use AryaHub\Core\Logger;
use AryaHub\Database\Database;
use AryaHub\Database\Migrator;
use AryaHub\Http\Kernel;
use AryaHub\Http\NullSessionResolver;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Router;
use AryaHub\Http\SessionResolver;
use AryaHub\Modules\Academic\AcademicController;
use AryaHub\Modules\Academic\AcademicService;
use AryaHub\Modules\Academic\ContentAdminController;
use AryaHub\Modules\Admin\AdminController;
use AryaHub\Modules\Admin\LogsController;
use AryaHub\Modules\Admin\UserDeletion;
use AryaHub\Modules\Admin\ContentPurge;
use AryaHub\Modules\Admin\PurgeController;
use AryaHub\Modules\Study\StudyController;
use AryaHub\Modules\Study\StudyPresence;
use AryaHub\Modules\Study\StudyRewards;
use AryaHub\Modules\Study\StudyService;
use AryaHub\Modules\Study\StudyWorld;
use AryaHub\Modules\Academic\BulkController;
use AryaHub\Modules\Academic\FileController;
use AryaHub\Modules\Academic\FileService;
use AryaHub\Modules\Academic\ImportController;
use AryaHub\Modules\Academic\ImportService;
use AryaHub\Modules\Academic\MergeController;
use AryaHub\Modules\Academic\SubjectDirectory;
use AryaHub\Core\Settings;
use AryaHub\Modules\Admin\MyData;
use AryaHub\Modules\Admin\SiteStatus;
use AryaHub\Modules\Analytics\LearningStats;
use AryaHub\Modules\Admin\MyDataController;
use AryaHub\Modules\Analytics\AnalyticsController;
use AryaHub\Modules\Analytics\DatasetExporter;
use AryaHub\Modules\Analytics\EventRecorder;
use AryaHub\Modules\Analytics\ExportController;
use AryaHub\Modules\Analytics\OverviewService;
use AryaHub\Modules\Audit\AuditLog;
use AryaHub\Modules\Auth\AuthController;
use AryaHub\Modules\Auth\AuthService;
use AryaHub\Modules\Auth\DbSessionResolver;
use AryaHub\Modules\Auth\DeviceService;
use AryaHub\Modules\Auth\LogMailer;
use AryaHub\Modules\Auth\Mailer;
use AryaHub\Modules\Auth\NativeMailer;
use AryaHub\Modules\Community\CommunityController;
use AryaHub\Modules\Community\CommunityService;
use AryaHub\Modules\Feedback\FeedbackController;
use AryaHub\Modules\Feedback\SuggestionController;
use AryaHub\Modules\Gamification\BadgeService;
use AryaHub\Modules\Gamification\ChallengeService;
use AryaHub\Modules\Gamification\Gamification;
use AryaHub\Modules\Gamification\GamificationController;
use AryaHub\Modules\Gamification\LeaderboardService;
use AryaHub\Modules\Gamification\StreakService;
use AryaHub\Modules\Gamification\XpRules;
use AryaHub\Modules\Gamification\XpService;
use AryaHub\Modules\Workspace\FocusService;
use AryaHub\Modules\Workspace\GoalService;
use AryaHub\Modules\Workspace\NoteService;
use AryaHub\Modules\Workspace\ProgressService;
use AryaHub\Modules\Workspace\SourceGuard;
use AryaHub\Modules\Workspace\TaskService;
use AryaHub\Modules\Workspace\PlannerService;
use AryaHub\Modules\Workspace\WorkspaceController;
use AryaHub\Modules\Quiz\AnswerHistory;
use AryaHub\Modules\Quiz\AttemptService;
use AryaHub\Modules\Quiz\QuizAdminController;
use AryaHub\Modules\Quiz\QuizController;
use AryaHub\Modules\Quiz\QuizService;
use AryaHub\Modules\Community\GroupController;
use AryaHub\Modules\Community\GroupService;
use AryaHub\Modules\Community\SearchService;
use AryaHub\Modules\Review\ReviewController;
use AryaHub\Modules\Review\ReviewService;
use AryaHub\Modules\Quiz\QuizAiController;
use AryaHub\Security\Cookies;
use AryaHub\Security\Passwords;
use AryaHub\Security\Csrf;
use AryaHub\Security\RateLimiter;
use AryaHub\Setup\SetupController;
use AryaHub\Setup\SetupService;
use AryaHub\View\View;

/** Composition root: the only place that wires services together. */
final class App
{
    /** Routes that are allowed to be public. Adding one here is a deliberate, reviewed act (a test pins this list). */
    public const PUBLIC_ROUTES = [
        'GET /', 'GET /reset-password', 'GET /api/health', 'GET /setup', 'POST /setup', 'POST /setup/admin',
        'POST /api/auth/register', 'POST /api/auth/login', 'POST /api/auth/logout', 'POST /api/auth/forgot-password', 'POST /api/auth/reset-password',
    ];

    /** @return array<string, mixed> */
    public static function build(Config $config, ?Database $db = null, ?Logger $logger = null, ?SessionResolver $sessions = null, ?Mailer $mailer = null): array
    {
        $db ??= new Database($config->db());
        $logger ??= new Logger($config->storagePath() . '/logs');
        $view = new View($config->templatesPath());
        $limiter = new RateLimiter($db, $config);
        $csrf = new Csrf($config->secret());
        $cookies = new Cookies($config);
        $migrator = new Migrator($db, $config->migrationsPath());
        $setup = new SetupService($config, $db, $migrator);

        $audit = new AuditLog($db);
        $events = new EventRecorder($db);
        $mailer ??= (($config->mail()['driver'] ?? ($config->isProduction() ? 'mail' : 'log')) === 'mail') ? new NativeMailer($config, $logger) : new LogMailer($config, $logger);
        $auth = new AuthService($db, $config, new DeviceService($db, $audit), $audit, $events, $mailer, new Passwords($config->password()));
        $sessions ??= new DbSessionResolver($auth, $cookies);
        $quizzes = new QuizService($db, $audit);
        $attempts = new AttemptService($db, $quizzes, $events, new AnswerHistory($db));
        $academic = new AcademicService($db, $events);
        $files = new FileService($db, new Settings($db), $audit, $config->storagePath());
        $academic->useFiles($files);
        $filesC = new FileController($files);
        $importC = new ImportController(new ImportService($db, $audit));

        $review = new ReviewService($db, $quizzes, $events, $academic);
        $attempts->onSubmitted($review->onQuizSubmitted(...));
        $reviewC = new ReviewController($review);

        $groupC = new GroupController(new GroupService($db, $audit), new SearchService($db));

        // Wave 2: gamification first (workspace/community call into it); rewards are decided server-side from events, never from requests.
        $xp = new XpService($db, $events); $streaks = new StreakService($db, $events);
        $badges = new BadgeService($db, $events, $streaks);
        $gam = new Gamification($db, $events, $xp, new XpRules($config->xp()), $badges, $streaks, new ChallengeService($db, $events, $xp, $audit));
        $attempts->onSubmitted($gam->onQuizSubmitted(...));
        $academic->onAssignmentCompleted($gam->onAssignmentCompleted(...));
        $src = new SourceGuard($db);
        $focus = new FocusService($db, $events, $gam, $src);
        $wsC = new WorkspaceController(new TaskService($db, $events, $gam, $src, $planner = new PlannerService($db)), new NoteService($db, $events, $src), new GoalService($db, $events), $focus, new ProgressService($db, $gam), $planner);
        $community = new CommunityService($db, $quizzes, $events, $audit, $gam, $config->community());
        $commC = new CommunityController($community, $quizzes);
        $aiC = new QuizAiController($quizzes, $community);
        $fbC = new FeedbackController($db, $events, $audit);
        $gamC = new GamificationController($gam, new LeaderboardService($db), $gam->challenges);

        $setupC = new SetupController($setup, $view, $auth);
        $authC = new AuthController($auth, $cookies, $config->sessionIdleDays() * 86400);
        $adminC = new AdminController($db, $auth, $audit, $deletion = new UserDeletion($db, $audit));
        $myC = new MyDataController(new MyData($db), $deletion);
        $logsC = new LogsController($db);
        $analyticsC = new AnalyticsController(new OverviewService($db), new LearningStats($db), new SiteStatus($db, $config->storagePath(), $config->root() . '/database/migrations'));
        $exportC = new ExportController(new DatasetExporter($db), $audit);
        $quizC = new QuizController($attempts);
        $quizAdminC = new QuizAdminController($db, $quizzes);
        $acadC = new AcademicController($academic);

        $r = new Router();
        $none = ['auth' => 'none'];
        $admin = ['auth' => 'admin'];
        // auth => 'none' is an explicit opt-out (and pinned by a test). Everything else needs a session; admin routes need the admin role.
        // The single-page app: the browser routes by the part after "#", so the server only ever serves this one shell.
        $shell = static fn(Request $q): Response => Response::html($view->render('shell', ['title' => 'AryaHub Learning', 'version' => Version::APP, 'base' => $q->basePath, 'inviteRequired' => $config->inviteCode() !== null], null));
        $r->add('GET', '/', $shell, $none);
        $r->add('GET', '/reset-password', $shell, $none);   // target of the reset email link; the browser reads ?token= and removes it from the address bar
        $r->add('GET', '/api/health', static function () use ($db): Response { $db->value('SELECT 1'); return Response::json(['status' => 'ok']); }, $none);
        $r->add('GET', '/setup', $setupC->show(...), $none);
        $r->add('POST', '/setup', $setupC->run(...), $none + ['rateLimit' => [20, 60]]);
        $r->add('POST', '/setup/admin', $setupC->createAdmin(...), $none + ['rateLimit' => [20, 60]]);

        // authentication
        $r->add('POST', '/api/auth/register', $authC->register(...), $none + ['rateLimit' => [30, 60]]);   // a class registers from one NAT address; the invite code is the real gate
        $r->add('POST', '/api/auth/login', $authC->login(...), $none + ['rateLimit' => [60, 60]]);   // per-account throttle in AuthService is the brute-force defence
        $r->add('POST', '/api/auth/logout', $authC->logout(...), $none);   // idempotent; clears the cookie even if already signed out
        $r->add('POST', '/api/auth/forgot-password', $authC->forgotPassword(...), $none + ['rateLimit' => [5, 60]]);
        $r->add('POST', '/api/auth/reset-password', $authC->resetPassword(...), $none + ['rateLimit' => [10, 60]]);
        $r->add('GET', '/api/auth/me', $authC->me(...), ['temporaryAllowed' => true]);
        $r->add('PATCH', '/api/me', $authC->updateProfile(...));
        $r->add('POST', '/api/auth/change-password', $authC->changePassword(...), ['rateLimit' => [10, 60], 'temporaryAllowed' => true]);
        $r->add('GET', '/api/auth/sessions', $authC->sessions(...));
        $r->add('DELETE', '/api/auth/sessions/{id}', $authC->revokeSession(...));

        // academic (student)
        $r->add('GET', '/api/dashboard', $acadC->dashboard(...));
        $r->add('GET', '/api/subjects', $acadC->subjects(...));
        $r->add('GET', '/api/assignments', $acadC->assignments(...));
        $r->add('GET', '/api/assignments/{id}', $acadC->assignment(...));
        $r->add('PUT', '/api/assignments/{id}/state', $acadC->setState(...));
        $r->add('GET', '/api/exams', $acadC->exams(...));
        $r->add('GET', '/api/exams/{id}', $acadC->exam(...));
        $r->add('GET', '/api/resources', $acadC->resources(...), ['rateLimit' => [60, 60]]);   // LIKE search: keep it cheap to abuse-proof
        $r->add('GET', '/api/resources/{id}', $acadC->resource(...));
        $r->add('GET', '/api/files/{id}', $filesC->download(...), ['rateLimit' => [120, 60]]);

        // quizzes (student)
        $r->add('GET', '/api/quizzes', $quizC->list(...));
        $r->add('GET', '/api/quizzes/{id}', $quizC->show(...));
        $r->add('GET', '/api/quizzes/{id}/attempts', $quizC->history(...));
        $r->add('POST', '/api/quizzes/{id}/attempts', $quizC->start(...), ['rateLimit' => [30, 60]]);
        $r->add('GET', '/api/attempts/{id}', $quizC->attempt(...));
        $r->add('PUT', '/api/attempts/{id}/answers/{qid}', $quizC->answer(...), ['rateLimit' => [300, 60], 'skipGlobalLimit' => true]);   // autosave: own generous per-user bucket
        $r->add('POST', '/api/attempts/{id}/submit', $quizC->submit(...), ['rateLimit' => [30, 60]]);
        $r->add('GET', '/api/attempts/{id}/result', $quizC->result(...));
        $r->add('POST', '/api/attempts/{id}/abandon', $quizC->abandon(...));

        // quizzes written with a chatbot (the platform calls no AI service; hourly budgets per person)
        $r->add('GET', '/api/quiz-ai/info', $aiC->info(...));
        $r->add('POST', '/api/quiz-ai/check', $aiC->check(...), ['rateLimit' => [60, 3600]]);
        $r->add('POST', '/api/quiz-ai/save', $aiC->save(...), ['rateLimit' => [15, 3600]]);
        $r->add('GET', '/api/admin/quizzes/{id}/json', $aiC->export(...), $admin);
        $r->add('POST', '/api/admin/moderation/quizzes/{id}/hide', $commC->hide(...), $admin);
        $r->add('GET', '/api/admin/settings/community-publishing', $commC->publishingSetting(...), $admin);
        $r->add('PUT', '/api/admin/settings/community-publishing', $commC->setPublishingSetting(...), $admin);

        // the signed-in person's own data
        $r->add('GET', '/api/me/data', $myC->counts(...));
        $r->add('GET', '/api/me/export', $myC->export(...), ['rateLimit' => [5, 3600]]);
        $r->add('DELETE', '/api/me', $myC->delete(...), ['rateLimit' => [5, 3600]]);

        // study groups, weekly challenge, search
        $r->add('GET', '/api/study-groups', $groupC->mine(...));
        $r->add('POST', '/api/study-groups', $groupC->create(...), ['rateLimit' => [5, 3600]]);
        $r->add('POST', '/api/study-groups/join', $groupC->join(...), ['rateLimit' => [10, 3600]]);   // also the defence against guessing codes
        $r->add('GET', '/api/study-groups/{id}', $groupC->show(...));
        $r->add('DELETE', '/api/study-groups/{id}', $groupC->delete(...));
        $r->add('POST', '/api/study-groups/{id}/leave', $groupC->leave(...));
        $r->add('DELETE', '/api/study-groups/{id}/members/{userId}', $groupC->removeMember(...));
        $r->add('POST', '/api/study-groups/{id}/quizzes', $groupC->addQuiz(...));
        $r->add('DELETE', '/api/study-groups/{id}/quizzes/{quizId}', $groupC->removeQuiz(...));
        $r->add('GET', '/api/weekly-challenge', $groupC->weekly(...));
        $r->add('GET', '/api/search', $groupC->search(...), ['rateLimit' => [30, 60]]);
        $r->add('GET', '/api/admin/study-groups', $groupC->adminGroups(...), ['auth' => 'admin']);
        $r->add('DELETE', '/api/admin/study-groups/{id}', $groupC->adminDeleteGroup(...), ['auth' => 'admin']);
        $r->add('GET', '/api/admin/weekly-challenges', $groupC->adminWeekly(...), ['auth' => 'admin']);
        $r->add('POST', '/api/admin/weekly-challenges', $groupC->adminCreateWeekly(...), ['auth' => 'admin']);
        $r->add('DELETE', '/api/admin/weekly-challenges/{id}', $groupC->adminDeleteWeekly(...), ['auth' => 'admin']);

        // mistake notebook, flashcards, daily mission
        $r->add('GET', '/api/review/today', $reviewC->today(...));
        $r->add('GET', '/api/review/cards', $reviewC->deck(...));
        $r->add('POST', '/api/review/answer', $reviewC->answer(...), ['rateLimit' => [120, 60], 'skipGlobalLimit' => true]);
        $r->add('PUT', '/api/review/settings', $reviewC->settings(...));
        $r->add('DELETE', '/api/review/items/{id}', $reviewC->remove(...));

        // workspace (student-private)
        $r->add('GET', '/api/workspace/planner', $wsC->planner(...));
        $r->add('GET', '/api/workspace/planner/draft', $wsC->plannerDraft(...));
        $r->add('GET', '/api/workspace/planner/reminders', $wsC->reminders(...));
        $r->add('PUT', '/api/workspace/planner/settings', $wsC->plannerSettings(...));
        $r->add('GET', '/api/workspace/planner/templates', $wsC->templates(...));
        $r->add('POST', '/api/workspace/planner/templates', $wsC->addTemplate(...));
        $r->add('DELETE', '/api/workspace/planner/templates/{id}', $wsC->deleteTemplate(...));
        $r->add('GET', '/api/workspace/tasks', $wsC->listTasks(...));
        $r->add('POST', '/api/workspace/tasks', $wsC->createTask(...));
        $r->add('POST', '/api/workspace/tasks/from-source', $wsC->taskFromSource(...));
        $r->add('PATCH', '/api/workspace/tasks/{id}', $wsC->updateTask(...));
        $r->add('DELETE', '/api/workspace/tasks/{id}', $wsC->deleteTask(...));
        $r->add('GET', '/api/workspace/notes', $wsC->listNotes(...));
        $r->add('POST', '/api/workspace/notes', $wsC->createNote(...));
        $r->add('GET', '/api/workspace/notes/{id}', $wsC->getNote(...));
        $r->add('PATCH', '/api/workspace/notes/{id}', $wsC->updateNote(...));
        $r->add('DELETE', '/api/workspace/notes/{id}', $wsC->deleteNote(...));
        $r->add('GET', '/api/workspace/goals', $wsC->listGoals(...));
        $r->add('POST', '/api/workspace/goals', $wsC->createGoal(...));
        $r->add('PATCH', '/api/workspace/goals/{id}', $wsC->updateGoal(...));
        $r->add('DELETE', '/api/workspace/goals/{id}', $wsC->deleteGoal(...));
        $r->add('GET', '/api/workspace/focus', $wsC->focusHistory(...));
        $r->add('GET', '/api/workspace/focus/current', $wsC->currentFocus(...));
        $r->add('POST', '/api/workspace/focus', $wsC->startFocus(...), ['rateLimit' => [30, 60]]);
        foreach (['pause', 'resume', 'finish', 'cancel'] as $act) { $r->add('POST', "/api/workspace/focus/{id}/$act", $wsC->focusAction($act)); }
        $r->add('GET', '/api/workspace/progress', $wsC->progress(...));

        // community: creator area, rating/reporting, creator card, feedback
        $r->add('GET', '/api/my/quizzes', $commC->mine(...));
        $r->add('POST', '/api/my/quizzes', $commC->create(...), ['rateLimit' => [10, 60]]);
        $r->add('POST', '/api/my/quizzes/validate', $commC->validate(...), ['rateLimit' => [60, 60]]);
        $r->add('GET', '/api/my/quizzes/{id}', $commC->show(...));
        $r->add('PUT', '/api/my/quizzes/{id}/draft', $commC->saveDraft(...));
        $r->add('GET', '/api/my/quizzes/{id}/versions/{n}/export', $commC->export(...));
        $r->add('GET', '/api/my/quizzes/{id}/versions/{n}/preview', $commC->preview(...));
        $r->add('POST', '/api/my/quizzes/{id}/submit-for-review', $commC->submit(...), ['rateLimit' => [20, 60]]);
        $r->add('POST', '/api/my/quizzes/{id}/withdraw', $commC->withdraw(...));
        $r->add('POST', '/api/my/quizzes/{id}/archive', $commC->archive(...));
        $r->add('POST', '/api/quizzes/{id}/rating', $commC->rate(...), ['rateLimit' => [30, 60]]);
        $r->add('POST', '/api/quizzes/{id}/reports', $commC->report(...), ['rateLimit' => [10, 60]]);
        $r->add('GET', '/api/creators/{id}', $commC->creator(...));
        $r->add('POST', '/api/feedback', $fbC->create(...), ['rateLimit' => [10, 60]]);
        $r->add('GET', '/api/feedback', $fbC->mine(...));
        $sugC = new SuggestionController($db, $audit);
        $r->add('POST', '/api/suggestions', $sugC->create(...), ['rateLimit' => [10, 3600]]);
        $r->add('GET', '/api/suggestions', $sugC->mine(...));
        $r->add('GET', '/api/admin/suggestions', $sugC->adminList(...), $admin);
        $r->add('PATCH', '/api/admin/suggestions/{id}', $sugC->adminUpdate(...), $admin);

        // study room (the timer itself is the existing focus session)
        $world = new StudyWorld($db);
        $studyC = new StudyController(new StudyService($db, $focus, $world, new StudyRewards($db, $xp, new XpRules($config->xp())), $presence = new StudyPresence($db, $config->secret())), $world);
        $r->add('GET', '/api/study', $studyC->show(...));
        $r->add('PUT', '/api/study/settings', $studyC->settings(...), ['rateLimit' => [60, 60]]);
        $r->add('POST', '/api/study/sessions', $studyC->start(...), ['rateLimit' => [30, 60]]);
        $r->add('GET', '/api/study/sessions/{id}/summary', $studyC->summary(...));
        $r->add('PUT', '/api/study/sessions/{id}/reflection', $studyC->reflect(...));
        $r->add('GET', '/api/study/progress', $studyC->progress(...), ['rateLimit' => [60, 60]]);
        $r->add('POST', '/api/study/presence', $studyC->presence(...), ['rateLimit' => [6, 60]]);
        $r->add('GET', '/api/study/garden', $studyC->garden(...));
        $r->add('GET', '/api/study/mixes', $studyC->mixes(...));
        $r->add('PUT', '/api/study/mixes', $studyC->saveMix(...), ['rateLimit' => [30, 60]]);
        $r->add('DELETE', '/api/study/mixes/{id}', $studyC->deleteMix(...));

        // gamification (read-only for students)
        $r->add('GET', '/api/gamification', $gamC->overview(...));
        $r->add('GET', '/api/gamification/badges', $gamC->badges(...));
        $r->add('GET', '/api/gamification/xp', $gamC->xpHistory(...));
        $r->add('GET', '/api/leaderboard', $gamC->leaderboard(...));
        $r->add('GET', '/api/leaderboard/creators', $gamC->creators(...));
        $r->add('GET', '/api/challenges', $gamC->listChallenges(...));
        $r->add('GET', '/api/challenges/{id}', $gamC->showChallenge(...));
        $r->add('POST', '/api/challenges/{id}/join', $gamC->joinChallenge(...));

        // admin
        $r->add('GET', '/api/admin/moderation/queue', $commC->queue(...), $admin);
        $r->add('POST', '/api/admin/moderation/quizzes/{id}/approve', $commC->approve(...), $admin);
        $r->add('POST', '/api/admin/moderation/quizzes/{id}/reject', $commC->reject(...), $admin);
        $r->add('GET', '/api/admin/reports', $commC->reports(...), $admin);
        $r->add('PATCH', '/api/admin/reports/{id}', $commC->resolveReport(...), $admin);
        $r->add('GET', '/api/admin/feedback', $fbC->adminList(...), $admin);
        $r->add('PATCH', '/api/admin/feedback/{id}', $fbC->adminUpdate(...), $admin);
        $r->add('GET', '/api/admin/challenges', $gamC->adminList(...), $admin);
        $r->add('POST', '/api/admin/challenges', $gamC->adminCreate(...), $admin);
        $r->add('PATCH', '/api/admin/challenges/{id}', $gamC->adminUpdate(...), $admin);
        $r->add('GET', '/api/admin/badges', $gamC->adminBadges(...), $admin);
        $r->add('GET', '/api/admin/users', $adminC->users(...), $admin);
        $r->add('GET', '/api/admin/users/{id}', $adminC->user(...), $admin);
        $r->add('PATCH', '/api/admin/users/{id}', $adminC->patchUser(...), $admin);
        $r->add('DELETE', '/api/admin/users/{id}', $adminC->deleteUser(...), $admin + ['rateLimit' => [10, 60]]);
        $r->add('POST', '/api/admin/users/{id}/temporary-password', $adminC->temporaryPassword(...), $admin + ['rateLimit' => [20, 3600]]);
        $r->add('GET', '/api/admin/devices', $adminC->devices(...), $admin);
        $r->add('PATCH', '/api/admin/devices/{id}', $adminC->patchDevice(...), $admin);
        $r->add('GET', '/api/admin/audit', $logsC->audit(...), $admin);
        $r->add('GET', '/api/admin/security-events', $logsC->securityEvents(...), $admin);
        $r->add('GET', '/api/admin/analytics/overview', $analyticsC->overview(...), $admin + ['rateLimit' => [30, 60]]);
        $r->add('GET', '/api/admin/analytics/learning', $analyticsC->learning(...), $admin + ['rateLimit' => [30, 60]]);
        $r->add('GET', '/api/admin/status', $analyticsC->status(...), $admin + ['rateLimit' => [30, 60]]);
        // Research datasets (pseudonymous). 10 exports per hour per admin; each one is audited.
        $r->add('GET', '/api/admin/export/{dataset}', $exportC->export(...), $admin + ['rateLimit' => [10, 3600]]);
        $r->add('POST', '/api/admin/subjects/{id}/merge', (new MergeController(new SubjectDirectory($db, $audit)))->run(...), $admin + ['rateLimit' => [30, 60]]);
        $r->add('POST', '/api/admin/content/bulk', (new BulkController($db, $audit))->run(...), $admin + ['rateLimit' => [60, 60]]);
        $purgeC = new PurgeController(new ContentPurge($db, $audit, $files));
        $r->add('POST', '/api/admin/purge/preview', $purgeC->preview(...), $admin + ['rateLimit' => [60, 60]]);
        $r->add('POST', '/api/admin/purge', $purgeC->delete(...), $admin + ['rateLimit' => [30, 60]]);
        $r->add('POST', '/api/admin/import', $importC->run(...), $admin + ['rateLimit' => [30, 60]]);
        $r->add('GET', '/api/admin/import/template/{entity}', $importC->template(...), $admin);
        $r->add('GET', '/api/admin/files', $filesC->index(...), $admin);
        $r->add('POST', '/api/admin/files', $filesC->upload(...), $admin + ['rateLimit' => [100, 60]]);
        $r->add('PUT', '/api/admin/files/limits', $filesC->limits(...), $admin);
        $r->add('DELETE', '/api/admin/files/{id}', $filesC->delete(...), $admin);
        foreach (['subjects', 'topics', 'assignments', 'exams', 'resources'] as $entity) {
            $c = new ContentAdminController($db, $audit, $entity);
            $r->add('GET', "/api/admin/$entity", $c->list(...), $admin);
            $r->add('POST', "/api/admin/$entity", $c->create(...), $admin);
            $r->add('PATCH', "/api/admin/$entity/{id}", $c->update(...), $admin);
            if (in_array($entity, ['assignments', 'exams'], true)) { $r->add('PUT', "/api/admin/$entity/{id}/links", $c->links(...), $admin); }
        }
        $r->add('POST', '/api/admin/quizzes/validate', $quizAdminC->validate(...), $admin);
        $r->add('POST', '/api/admin/quizzes', $quizAdminC->create(...), $admin);
        $r->add('GET', '/api/admin/quizzes', $quizAdminC->list(...), $admin);
        $r->add('GET', '/api/admin/quizzes/{id}', $quizAdminC->show(...), $admin);
        $r->add('GET', '/api/admin/quizzes/{id}/versions/{n}/export', $quizAdminC->export(...), $admin);
        $r->add('GET', '/api/admin/quizzes/{id}/versions/{n}/preview', $quizAdminC->preview(...), $admin);
        $r->add('PUT', '/api/admin/quizzes/{id}/draft', $quizAdminC->saveDraft(...), $admin);
        $r->add('POST', '/api/admin/quizzes/{id}/publish', $quizAdminC->publish(...), $admin);
        $r->add('POST', '/api/admin/quizzes/{id}/archive', $quizAdminC->archive(...), $admin);

        $kernel = new Kernel($r, $sessions, $limiter, $csrf, $config, $logger, $view);
        return compact('kernel', 'db', 'config', 'logger', 'limiter', 'csrf', 'cookies', 'view', 'migrator', 'setup', 'auth', 'audit', 'events', 'quizzes', 'attempts', 'academic', 'gam', 'focus', 'presence');
    }

    /** Web entry point (public/index.php). */
    public static function run(string $root): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        @ini_set('error_log', $root . '/storage/logs/php-error.log');
        // Warnings/notices become exceptions: they get logged and answered with a clean 500 instead of corrupting output.
        set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
            if (!(error_reporting() & $no)) { return false; }
            throw new \ErrorException($str, 0, $no, $file, $line);
        });
        try {
            $config = Config::load($root);
            $app = self::build($config);
            $app['kernel']->handle(Request::fromGlobals($config))->emit();
        } catch (\Throwable $e) {
            // Bootstrap failure (missing/invalid config). Details go to the log, never to the visitor.
            error_log('[aryahub] bootstrap failure: ' . $e::class . ': ' . $e->getMessage());
            $r = Response::json(['error' => ['code' => 'UNAVAILABLE', 'message' => 'The service is not available right now.']], 503);
            $r->headers['Cache-Control'] = 'no-store';
            $r->emit();
        }
    }
}
