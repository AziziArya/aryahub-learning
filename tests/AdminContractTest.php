<?php
declare(strict_types=1);

require_once __DIR__ . '/ApiTestCase.php';

/**
 * The admin pages (public/assets/js/pages/admin/*.js) and the JSON they read must agree.
 * CONTRACT lists, per page: the exact requests the page sends, the response paths it reads, and literal snippets of the page
 * source that prove the page reads those paths. The server side is checked with real requests on seeded data; the JS side
 * statically. When a page changes, update its row here in the same commit (CLAUDE.md).
 * Path syntax: 'a.b' is a key, 'a[].b' means at least one element of list a has key b. A key may hold null.
 */
final class AdminContractTest extends ApiTestCase
{
    private const CONTRACT = [
        'dashboard.js' => [
            'requests' => ['/api/admin/analytics/overview?days=7' => ['overview.activeUsers', 'overview.signedInUsers', 'overview.quizzes.attempts',
                'overview.assignments.completions', 'overview.events[].event', 'overview.events[].count']],
            'js' => ['adminApi.overview(7)', 'a=d.overview??{}', 'a.activeUsers', 'a.signedInUsers', 'a.quizzes?.attempts', 'a.assignments?.completions',
                'a.events', 'x.event||', 'x.count'],
        ],
        'analytics.js' => [
            'requests' => ['/api/admin/analytics/overview?days=30' => ['overview.activeUsers', 'overview.signedInUsers', 'overview.quizzes.attempts',
                'overview.quizzes.averagePercentage', 'overview.dailyActiveUsers[].date', 'overview.dailyActiveUsers[].activeUsers'],
                '/api/admin/analytics/learning?days=30' => ['learning.hardest[].prompt', 'learning.hardest[].quizTitle', 'learning.hardest[].answers', 'learning.hardest[].pct', 'learning.weak', 'learning.slowest', 'learning.changed', 'learning.historyAvailable']],
            'js' => ['adminApi.learning(30)', 'l.hardest', 'x.prompt', 'x.quizTitle,x.answers,x.pct', 'l.weak', 'x.subject,x.topic', 'l.historyAvailable', 'l.slowest', 'x.seconds', 'l.changed', 'x.changes', 'adminApi.overview(30)', 'a=d.overview??{}', 'a.quizzes?.averagePercentage', 'a.dailyActiveUsers', 'x.date,x.activeUsers'],
        ],
        'status.js' => [
            'requests' => ['/api/admin/status' => ['version', 'activeDay', 'activeWeek', 'lastBackupAt', 'pendingMigrations', 'errors']],
            'js' => ['adminApi.siteStatus()', 'd.activeDay', 'd.activeWeek', 'd.lastBackupAt', 'd.version', 'd.pendingMigrations', 'd.errors', 'date(x.at)', 'x.level', 'x.message'],
        ],
        'home.js' => [
            'requests' => [
                '/api/admin/status' => ['errors'],
                '/api/admin/suggestions?page=1&pageSize=5&status=new' => ['total', 'suggestions[].message', 'suggestions[].from.displayName', 'suggestions[].createdAt'],
                '/api/admin/moderation/queue' => ['queue[].title', 'queue[].submittedAt'],
            ],
            'js' => ['adminApi.siteStatus()', "adminApi.suggestions({ page: 1, pageSize: 5, status: 'new' })", 'adminApi.moderation()', 'm.queue', 'x.title', 'x.submittedAt',
                's.total', 's.suggestions', 'x.message', 'x.from?.displayName', 'x.createdAt', 'd.errors', 'x.level', 'x.at'],
        ],
        'users.js' => [
            'requests' => [
                '/api/admin/users?page=1&pageSize=25' => ['total', 'users[].id', 'users[].displayName', 'users[].email', 'users[].role', 'users[].accountStatus', 'users[].lastLoginAt', 'users[].deviceCount'],
                '/api/admin/users?page=1&pageSize=25&q=reader&role=student&accountStatus=active' => ['total', 'users[].id', 'users[].displayName', 'users[].email'],
            ],
            'js' => ['adminApi.users({ page: state.page, pageSize: PAGE_SIZE, q: state.q, role: state.role, accountStatus: state.accountStatus })', 'd.users', 'd.total', 'x.id', 'x.displayName',
                'x.email', 'x.role', 'x.accountStatus', 'x.lastLoginAt', 'x.deviceCount',
                'adminApi.user(id)', 'd.user', 'u.displayName', 'u.email', 'u.role', 'u.accountStatus', 'u.createdAt', 'u.lastLoginAt', 'u.activity?.[key]', 'u.deletion', 'd.allowed', 'd.blockers',
                'd.quizzesDeleted', 'd.quizzesArchived', 'u.temporaryAccess', 't.available', 't.active', 't.expired', 'adminApi.temporaryPassword(u.id, body)', 'body.password', 'r.password', 'r.expiresAt', 'adminApi.patchUser(u.id, body)', 'body.displayName', 'body.role', 'body.accountStatus', 'adminApi.deleteUser(u.id, u.email)'],
        ],
        'suggestions.js' => [
            'requests' => ['/api/admin/suggestions?page=1&pageSize=20&status=new' => ['total', 'suggestions[].adminNote', 'suggestions[].id', 'suggestions[].targetType', 'suggestions[].targetTitle', 'suggestions[].kind',
                'suggestions[].message', 'suggestions[].status', 'suggestions[].from.displayName', 'suggestions[].createdAt']],
            'js' => ['adminApi.suggestions({ page: current, pageSize: PAGE_SIZE, status: status || null })', 'const PAGE_SIZE = 20', 'd.total', 'x.adminNote', 'd.suggestions', 'x.targetType', 'x.targetTitle', 'x.kind', 'x.message', 'x.status', 'x.from?.displayName', 'x.createdAt',
                'adminApi.updateSuggestion(x.id, { status: next, note: note.value.trim() })'],
        ],
        'logs.js' => [
            'requests' => [
                '/api/admin/audit?page=1&pageSize=50' => ['audit[].action', 'audit[].entityType', 'audit[].actor.displayName', 'audit[].createdAt', 'total', 'page', 'pageSize'],
                '/api/admin/security-events?page=1&pageSize=50' => ['events[].type', 'events[].user.displayName', 'events[].device', 'events[].createdAt'],
            ],
            'js' => ['adminApi.audit(auditQuery(', 'actionPrefix', 'entityType', 'a.total', 'a.pageSize', 'a.page', 'adminApi.security({page:1,pageSize:50})', 'a.audit', 'x.action', 'x.entityType',
                'x.actor?.displayName', 's.events', 'x.type', 'x.user?.displayName', 'x.device?.type', 'x.createdAt'],
        ],
        'feedback.js' => [
            'requests' => ['/api/admin/feedback?page=1&pageSize=100' => ['feedback[].id', 'feedback[].title', 'feedback[].category', 'feedback[].from.displayName',
                'feedback[].status', 'feedback[].createdAt']],
            'js' => ['adminApi.feedback({page:1,pageSize:100})', 'd.feedback', 'x.title', 'x.category', 'x.from?.displayName', 'selected:v===x.status',
                'adminApi.updateFeedback(x.id,', 'x.createdAt'],
        ],
        'quizzes.js' => [
            'requests' => ['/api/admin/quizzes' => ['quizzes[].id', 'quizzes[].title', 'quizzes[].type', 'quizzes[].status']],   // the JSON export (j.quiz) is pinned by QuizAiTest
            'js' => ['adminApi.quizzes()', 'd.quizzes', 'x.title', "x.type==='community'", 'x.status', 'adminApi.publishQuiz(x.id)', 'adminApi.archiveQuiz(x.id)', 'adminApi.quizJson(x.id)', 'j.quiz', "purgeDialog({ entity: 'quizzes'"],
        ],
        'moderation.js' => [
            'requests' => [
                '/api/admin/moderation/queue' => ['queue[].quizId', 'queue[].title', 'queue[].submittedAt', 'queue[].versionNumber'],
                '/api/admin/settings/community-publishing' => ['available', 'mode'],
                '/api/admin/reports?status=open' => ['reports[].id', 'reports[].quiz.id', 'reports[].quiz.title', 'reports[].reason', 'reports[].status'],
            ],
            'js' => ['adminApi.moderation()', "adminApi.reports({status:'open'})", 'd.queue', 'x.title', 'date(x.submittedAt)', 'adminApi.approve(x.quizId)',
                'adminApi.reject(x.quizId,n)', 'r.reports', 'x.quiz?.title', 'x.reason', 'adminApi.quizDefinition(x.quizId,x.versionNumber)', 'def.questions', 'adminApi.publishing()', 's.mode', 's.available', 'adminApi.setPublishing(', 'adminApi.hideQuiz(x.quiz.id)', 'adminApi.resolveReport(x.id,'],
        ],
        'challenges.js' => [
            'requests' => [
                '/api/admin/challenges' => ['challenges[].title', 'challenges[].type', 'challenges[].target', 'challenges[].status', 'challenges[].rewardXp'],
                '/api/admin/badges' => ['badges[].name', 'badges[].code'],
                '/api/admin/weekly-challenges' => ['available', 'challenges[].id', 'challenges[].quizTitle', 'challenges[].startAt', 'challenges[].endAt'],
                '/api/admin/study-groups' => ['available', 'groups[].id', 'groups[].name', 'groups[].owner', 'groups[].members', 'groups[].createdAt'],
                '/api/quizzes' => ['quizzes[].id', 'quizzes[].title'],
            ],
            'js' => ['adminApi.challenges()', 'adminApi.badges()', 'd.challenges', 'x.title,x.type,x.target,x.status,x.rewardXp', 'b.badges', 'x.name', 'x.code',
                'adminApi.weekly()', 'adminApi.studyGroups()', 'adminApi.quizChoices()', 'q.quizzes', 'w.available', 'w.challenges', 'x.quizTitle,date(x.startAt),date(x.endAt)', 'adminApi.deleteWeekly(x.id)', 'g.available', 'g.groups', 'x.name,x.owner,x.members,date(x.createdAt)', 'adminApi.deleteStudyGroup(x.id)'],
        ],
        'content.js' => [
            'requests' => [
                '/api/admin/subjects' => ['subjects[].name', 'subjects[].status', 'subjects[].createdAt'],
                '/api/admin/topics' => ['topics[].name', 'topics[].status', 'topics[].createdAt'],
                '/api/admin/assignments' => ['assignments[].title', 'assignments[].status', 'assignments[].createdAt'],
                '/api/admin/exams' => ['exams[].title', 'exams[].status', 'exams[].createdAt'],
                '/api/admin/resources' => ['resources[].title', 'resources[].status', 'resources[].createdAt'],
                '/api/admin/files' => ['limits.available', 'limits.appMaxFile', 'limits.maxFile', 'limits.quota', 'limits.used', 'limits.extensions', 'limits.settingsAvailable', 'files'],
            ],
            'js' => ["['subjects','درس‌ها'],['topics','موضوع‌ها'],['assignments','تکالیف'],['exams','امتحان‌ها'],['resources','منابع']", 'adminApi.content(id)',
                'd[id]', "named(id) ? 'name' : 'title'", 'x[key]', 'x.status', 'x.createdAt', 'x.examAt', 'x.dueAt', "adminApi.content('subjects')).subjects", "adminApi.content('topics')).topics",
                't.subjectId', 'adminApi.createContent(entity, data)', 'adminApi.updateContent(entity, item.id, data)', 'result[entity.slice(0, -1)]', 'adminApi.files()', 'limits.appMaxFile', 'limits.quota', 'bulk.checkbox(x.id, x[key])', 'data.subjectName', 'data.topicName', 'mergePanel({ subjects: rows', 'purgeDialog({ entity: id, ids: [x.id]'],
        ],
    ];

    /** Pages whose data is not JSON read by key: export.js downloads a file (its contract is pinned by ExportTest). common.js is shared helpers. */
    private const NOT_JSON_PAGES = ['common.js', 'export.js'];

    private function src(string $page): string { return (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/pages/admin/' . $page); }

    private static function has(mixed $v, array $path): bool
    {
        if ($path === []) { return true; }
        $seg = array_shift($path);
        if (str_ends_with($seg, '[]')) {
            $list = is_array($v) && array_key_exists(substr($seg, 0, -2), $v) ? $v[substr($seg, 0, -2)] : null;
            if (!is_array($list) || !array_is_list($list) || $list === []) { return false; }
            foreach ($list as $el) { if (self::has($el, $path)) { return true; } }
            return false;
        }
        return is_array($v) && array_key_exists($seg, $v) && self::has($v[$seg], $path);
    }

    /** Data for every admin page, made through the API. @return array{0: Client, 1: Client} the admin and a student */
    private function seed(): array
    {
        $adm = $this->admin();
        $s = $this->student('reader@example.test', 'Reader');
        $this->takeQuiz($s, $quiz = $this->publishQuiz($adm));
        $this->json($s->post('/api/study-groups', ['name' => 'Readers']), 201);
        $this->json($adm->post('/api/admin/weekly-challenges', ['quizId' => $quiz, 'startAt' => '2026-05-01T00:00:00Z', 'endAt' => '2026-05-08T00:00:00Z']), 201);
        $this->assertSame(401, $this->client('198.51.100.200')->login('reader@example.test', 'wrong password!')->status, 'a failed login is a security event');
        $this->json($s->post('/api/feedback', ['category' => 'bug', 'title' => 'Quiz freezes', 'message' => 'It stops at question 3.']), 201);
        $this->json($adm->post('/api/admin/challenges', ['title' => 'Two quizzes', 'type' => 'quizzes_completed', 'target' => 2, 'startAt' => '2026-04-30T00:00:00Z',
            'endAt' => '2026-05-10T00:00:00Z', 'status' => 'active', 'rewardXp' => 30]), 201);
        $subject = $this->json($adm->post('/api/admin/subjects', ['name' => 'Networks']), 201)['subject']['id'];
        $this->json($adm->post('/api/admin/topics', ['subjectId' => $subject, 'name' => 'Routing']), 201);
        $this->json($adm->post('/api/admin/assignments', ['title' => 'Read chapter 1']), 201);
        $this->json($adm->post('/api/admin/exams', ['title' => 'Midterm', 'examAt' => '2026-06-01T10:00:00Z']), 201);
        $this->json($adm->post('/api/admin/resources', ['title' => 'Notes', 'resourceType' => 'text']), 201);
        $this->json($s->post('/api/suggestions', ['kind' => 'wrong', 'targetType' => 'general', 'message' => 'A typo on the first page']), 201);
        return [$adm, $s];
    }

    /** Two community quizzes waiting for review, from two creators. @return list<string> their ids */
    private function submitForReview(): array
    {
        $ids = [];
        foreach (['creator-a@example.test', 'creator-b@example.test'] as $email) {
            $c = $this->student($email, 'Creator');
            $id = $this->json($c->post('/api/my/quizzes', ['definition' => $this->sampleQuiz()]), 201)['quizId'];
            $this->json($c->post("/api/my/quizzes/$id/submit-for-review"));
            $ids[] = $id;
        }
        return $ids;
    }

    public function testEveryAdminPageHasAContractRow(): void
    {
        $pages = array_map('basename', glob(dirname(__DIR__) . '/public/assets/js/pages/admin/*.js') ?: []);
        sort($pages);
        $listed = array_merge(array_keys(self::CONTRACT), self::NOT_JSON_PAGES);
        sort($listed);
        $this->assertSame($pages, $listed, 'every admin page needs a CONTRACT row (or a reason in NOT_JSON_PAGES)');
    }

    public function testThePagesReadTheKeysOfTheContract(): void
    {
        foreach (self::CONTRACT as $page => $c) {
            $src = $this->src($page);
            foreach ($c['js'] as $needle) { $this->assertContains($needle, $src, "$page should contain $needle"); }
        }
        // The old wrong reads must not come back.
        foreach (['dashboard.js' => ['d.analytics', 'x.eventName'], 'analytics.js' => ['d.analytics', 'x.count'], 'quizzes.js' => ['pageSize', 'x.quizType'],
                  'moderation.js' => ['approve(x.id)', 'reject(x.id', 'x.createdAt'], 'feedback.js' => ['value:x.status']] as $page => $gone) {
            foreach ($gone as $needle) { $this->assertNotContains($needle, $this->src($page), "$page must not read $needle"); }
        }
    }

    public function testTheServerAnswersEveryPageRequestWithTheKeysThePageReads(): void
    {
        [$adm, $s] = $this->seed();
        // One community quiz goes live and gets an open report (only published community quizzes can be reported); the other stays in the queue.
        [$live] = $this->submitForReview();
        $this->json($adm->post("/api/admin/moderation/quizzes/$live/approve", []));
        $this->json($s->post("/api/quizzes/$live/reports", ['reason' => 'Spam content']), 201);
        foreach (self::CONTRACT as $page => $c) {
            foreach ($c['requests'] as $url => $paths) {
                $body = $this->json($adm->get($url));
                foreach ($paths as $path) { $this->assertTrue(self::has($body, explode('.', $path)), "$page: GET $url has no $path"); }
            }
        }
    }

    public function testModerationApprovesAndRejectsByTheQuizIdOfTheQueue(): void
    {
        $adm = $this->admin();
        [$a, $b] = $this->submitForReview();
        $queue = $this->json($adm->get('/api/admin/moderation/queue'))['queue'];
        $ids = array_column($queue, 'quizId');
        sort($ids); $expect = [$a, $b]; sort($expect);
        $this->assertSame($expect, $ids, 'the queue identifies quizzes by quizId');
        $this->assertFalse(array_key_exists('id', $queue[0]), 'there is no "id" key: a page reading x.id would send undefined');

        // Exactly what moderation.js sends: approve(x.quizId) with {} and reject(x.quizId, note) with {note}.
        $this->json($adm->post("/api/admin/moderation/quizzes/$a/approve", []));
        $this->json($adm->post("/api/admin/moderation/quizzes/$b/reject", ['note' => 'Question 2 is ambiguous']));
        $this->assertSame([], $this->json($adm->get('/api/admin/moderation/queue'))['queue'], 'both left the queue');
        $this->assertSame(['published', 'rejected'], [(string) $this->db->value('SELECT status FROM quizzes WHERE id = ?', [$a]), (string) $this->db->value('SELECT status FROM quizzes WHERE id = ?', [$b])]);
        $this->assertSame(400, $adm->post('/api/admin/moderation/quizzes/undefined/approve', [])->status, 'the old bug: "undefined" is not a quiz id');
    }

    public function testTheQuizListTakesNoPagingAndReportsTheType(): void
    {
        $adm = $this->admin();
        $this->publishQuiz($adm);
        $this->assertSame(400, $adm->get('/api/admin/quizzes?page=1&pageSize=100')->status, 'the list is not paged; the page must not send page/pageSize');
        $this->assertSame(['official'], array_column($this->json($adm->get('/api/admin/quizzes'))['quizzes'], 'type'));
    }

    /** The detail card, the edit form and the deletion section of users.js: the keys it reads and the requests it sends, against the real API. */
    public function testTheUsersPageDetailEditAndDeleteMatchTheApi(): void
    {
        [$adm] = $this->seed();
        $id = $this->userId('reader@example.test');
        $src = $this->src('users.js');
        $this->assertSame(1, preg_match('/const ACTIVITY = \[(.*?)\n\];/s', $src, $block), 'the activity list of the page is found');
        preg_match_all("/\['(\w+)', '/", $block[1], $keys);
        $this->assertTrue(count($keys[1]) >= 15, 'the page shows the activity counts');

        $body = $this->json($adm->get("/api/admin/users/$id"));
        foreach (['user.id', 'user.displayName', 'user.email', 'user.role', 'user.accountStatus', 'user.createdAt', 'user.lastLoginAt', 'user.deletion.allowed', 'user.deletion.blockers',
                  'user.deletion.quizzesDeleted', 'user.deletion.quizzesArchived', 'user.temporaryAccess.available', 'user.temporaryAccess.active', 'user.temporaryAccess.expired'] as $path) {
            $this->assertTrue(self::has($body, explode('.', $path)), "GET /api/admin/users/{id} has no $path");
        }
        foreach ($keys[1] as $key) { $this->assertTrue(self::has($body, ['user', 'activity', $key]), "the page shows activity.$key but the API has no such count"); }

        $made = $this->json($adm->post("/api/admin/users/$id/temporary-password", []), 201);
        foreach (['password', 'expiresAt'] as $key) { $this->assertTrue(isset($made[$key]), "temporary-password has no $key"); }

        // The three bodies the page sends: a rename, a role/status change, and the deletion with the e-mail typed again.
        $r = $adm->patch("/api/admin/users/$id", ['displayName' => 'Reader Person']);
        $this->assertSame([200, 'Reader Person'], [$r->status, $this->json($r)['user']['displayName']]);
        $this->assertSame(200, $adm->patch("/api/admin/users/$id", ['role' => 'student', 'accountStatus' => 'suspended'])->status);
        $this->assertSame(204, $adm->call('DELETE', "/api/admin/users/$id", ['confirmEmail' => 'reader@example.test'])->status);
        $this->assertSame(404, $adm->get("/api/admin/users/$id")->status);
    }
}
