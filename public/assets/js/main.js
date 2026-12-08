// Entry point: mount the shell, find out who is signed in, then route by the part of the address after "#".
import { replaceChildrenOf } from './core/dom.js';
import { fa } from './core/fa.js';
import { auth, loadMe, logout, markExpired, isAdmin } from './core/auth.js';
import { setUnauthorizedHandler } from './core/api.js';
import { BASE } from './core/base.js';
import { createRouter, matchRoute, parseHash, hrefFor } from './core/router.js';
import { announce, setTitle, focusHeading, setupLiveRegion, setBusy } from './core/a11y.js';
import { mountShell } from './ui/shell.js';
import { skeleton, errorState, infoDialog, confirmDialog } from './ui/feedback.js';
import { setupPwa } from './ui/pwa.js';
import { startSync, unsentCount, clearQueue } from './core/sync.js';

const routes = [
  { path: '/', access: 'auth', load: () => (isAdmin() ? import('./pages/admin/home.js') : import('./pages/student/dashboard.js')) },
  { path: '/workspace', access: 'auth', load: () => import('./pages/student/workspace.js') },
  { path: '/workspace/planner', access: 'auth', load: () => import('./pages/student/workspace-planner.js') },
  { path: '/workspace/tasks', access: 'auth', load: () => import('./pages/student/workspace-tasks.js') },
  { path: '/workspace/notes', access: 'auth', load: () => import('./pages/student/workspace-notes.js') },
  { path: '/workspace/goals', access: 'auth', load: () => import('./pages/student/workspace-goals.js') },
  { path: '/workspace/focus', access: 'auth', load: () => import('./pages/student/workspace-focus.js') },
  { path: '/workspace/progress', access: 'auth', load: () => import('./pages/student/workspace-progress.js') },
  { path: '/study', access: 'auth', load: () => import('./pages/student/study.js') },
  { path: '/suggestions', access: 'auth', load: () => import('./pages/student/suggestions.js') },
  { path: '/subjects', access: 'auth', load: () => import('./pages/student/subjects.js') },
  { path: '/assignments', access: 'auth', load: () => import('./pages/student/assignments.js') },
  { path: '/assignments/:id', access: 'auth', load: () => import('./pages/student/assignment.js') },
  { path: '/exams', access: 'auth', load: () => import('./pages/student/exams.js') },
  { path: '/exams/:id', access: 'auth', load: () => import('./pages/student/exam.js') },
  { path: '/resources', access: 'auth', load: () => import('./pages/student/resources.js') },
  { path: '/resources/:id', access: 'auth', load: () => import('./pages/student/resource.js') },
  { path: '/admin', access: 'admin', load: () => import('./pages/admin/dashboard.js') },
  { path: '/admin/users', access: 'admin', load: () => import('./pages/admin/users.js') },
  { path: '/admin/content', access: 'admin', load: () => import('./pages/admin/content.js') },
  { path: '/admin/quizzes', access: 'admin', load: () => import('./pages/admin/quizzes.js') },
  { path: '/admin/moderation', access: 'admin', load: () => import('./pages/admin/moderation.js') },
  { path: '/admin/analytics', access: 'admin', load: () => import('./pages/admin/analytics.js') },
  { path: '/admin/logs', access: 'admin', load: () => import('./pages/admin/logs.js') },
  { path: '/admin/status', access: 'admin', load: () => import('./pages/admin/status.js') },
  { path: '/admin/export', access: 'admin', load: () => import('./pages/admin/export.js') },
  { path: '/admin/suggestions', access: 'admin', load: () => import('./pages/admin/suggestions.js') },
  { path: '/admin/feedback', access: 'admin', load: () => import('./pages/admin/feedback.js') },
  { path: '/admin/challenges', access: 'admin', load: () => import('./pages/admin/challenges.js') },
  { path: '/community', access: 'auth', load: () => import('./pages/student/community.js') },
  { path: '/community/new', access: 'auth', load: () => import('./pages/student/community-new.js') },
  { path: '/profile', access: 'auth', load: () => import('./pages/student/profile.js') },
  { path: '/gamification', access: 'auth', load: () => import('./pages/student/gamification.js') },
  { path: '/my-data', access: 'auth', load: () => import('./pages/student/my-data.js') },
  { path: '/groups', access: 'auth', load: () => import('./pages/student/groups.js') },
  { path: '/search', access: 'auth', load: () => import('./pages/student/search.js') },
  { path: '/review', access: 'auth', load: () => import('./pages/student/review.js') },
  { path: '/quiz-ai', access: 'auth', load: () => import('./pages/student/quiz-ai.js') },
  { path: '/quizzes', access: 'auth', load: () => import('./pages/student/quizzes.js') },
  { path: '/quizzes/:id/history', access: 'auth', load: () => import('./pages/student/quiz-history.js') },
  { path: '/quizzes/:id', access: 'auth', load: () => import('./pages/student/quiz.js') },
  { path: '/attempts/:id/result', access: 'auth', load: () => import('./pages/student/quiz-result.js') },
  { path: '/attempts/:id', access: 'auth', load: () => import('./pages/student/quiz-player.js') },
  { path: '/login', access: 'anon', load: () => import('./pages/auth/login.js') },
  { path: '/register', access: 'anon', load: () => import('./pages/auth/register.js') },
  { path: '/forgot', access: 'anon', load: () => import('./pages/auth/forgot.js') },
  { path: '/reset-password', access: 'any', load: () => import('./pages/auth/reset.js') },
  { path: '/new-password', access: 'auth', load: () => import('./pages/auth/new-password.js') },
];

// The emailed reset link is a real address (/reset-password?token=...). Keep the token in memory only and clean the address bar.
let resetToken = null;
if (window.location.pathname === `${BASE}/reset-password`) {
  resetToken = new URLSearchParams(window.location.search).get('token');
  window.history.replaceState(null, '', `${BASE}/#/reset-password`);
}

let main; let router; let renderId = 0;

async function show({ path, query }) {
  const id = ++renderId;
  const found = matchRoute(routes, path);
  const status = auth.get().status;
  if (found?.route.access === 'auth' && status !== 'authenticated') { router.go('/login', { next: path }); return; }
  if (found?.route.access === 'admin' && status !== 'authenticated') { router.go('/login', { next: path }); return; }
  if (path === '/admin' && status === 'authenticated' && !isAdmin()) { router.go('/'); return; }   // a student who types #/admin lands on their own home
  if (found?.route.access === 'admin' && status === 'authenticated' && !isAdmin()) { replaceChildrenOf(main, (await import('./pages/errors.js')).forbidden()); return; }
  if (found?.route.access === 'anon' && status === 'authenticated') { router.go('/'); return; }
  // A temporary password opens one page only (the server refuses everything else anyway).
  const mustChange = status === 'authenticated' && auth.get().user?.mustChangePassword === true;
  if (mustChange && path !== '/new-password') { router.go('/new-password'); return; }
  if (!mustChange && path === '/new-password' && status === 'authenticated') { router.go('/'); return; }
  setBusy(main, true);
  replaceChildrenOf(main, skeleton());
  try {
    const page = found ? await found.route.load() : (await import('./pages/errors.js')).notFound;
    if (id !== renderId) { return; }
    const view = await page.render({ params: found?.params ?? {}, query, resetToken, go: (p, q) => router.go(p, q) });
    if (id !== renderId) { return; }
    replaceChildrenOf(main, view);
    setTitle(page.title, fa.app.product); announce(page.title ?? fa.app.name); focusHeading(main);
  } catch (error) {
    if (id !== renderId || error?.code === 'SESSION_REPLACED') { return; }   // replaced: the sign-in page is on its way
    replaceChildrenOf(main, errorState({ error, onRetry: () => show({ path, query }) }));
  } finally {
    setBusy(main, false);
  }
}

async function onLogout() {
  // Unsent notes and tasks leave the device with the account, so ask first.
  if (unsentCount() > 0) {
    if (!(await confirmDialog({ title: fa.offline.logoutTitle, text: fa.offline.logoutText, danger: true }))) { return; }
    clearQueue();
  }
  try { await logout(); } finally { router.go('/login'); }
}

/** Says why the session ended, then goes to the sign-in page (keeping ?next= when the router is already there). */
function sessionEnded(text) {
  infoDialog({ title: fa.states.sessionTitle, text, button: fa.states.sessionButton, onClose: () => {
    const { path } = parseHash(window.location.hash);
    if (path !== '/login') { router.go('/login', { next: path }); }
  } });
}

// Another device signed in: nothing on this page can be retried, so go straight to the sign-in page, which says why.
const replacedQuery = () => { const { path } = parseHash(window.location.hash); return { reason: 'replaced', ...(path === '/login' ? {} : { next: path }) }; };

setUnauthorizedHandler((path, error) => {
  const replaced = error.code === 'SESSION_REPLACED';
  if (auth.get().status !== 'authenticated' || (!replaced && path.startsWith('/api/auth/'))) { return; }
  markExpired();
  if (replaced) { router.go('/login', replacedQuery()); } else { sessionEnded(fa.states.sessionText); }
});

async function boot() {
  setBusy(main, true);
  replaceChildrenOf(main, skeleton());
  let ended;
  try { ended = await loadMe(); } catch (error) { replaceChildrenOf(main, errorState({ error, onRetry: boot })); return; }
  if (ended === 'SESSION_REPLACED') { window.location.hash = hrefFor('/login', replacedQuery()); }
  router.start();
  startSync();
}

const root = document.getElementById('app');
({ main } = mountShell(root, { onLogout }));
setupLiveRegion(root);
router = createRouter(show);
setupPwa();
boot();
