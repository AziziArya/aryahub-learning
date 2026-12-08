// The frame around every page: skip link, navigation (ink rail on wide screens, bottom bar on phones), offline banner, main area, credit.
// Quiz attempts and the focus timer use focus mode: no global navigation, only a way out.
import { h, append } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { auth } from '../core/auth.js';
import { announce } from '../core/a11y.js';
import { credit } from './credit.js';
import { icon } from './icons.js';
import { adminTag } from './admin-tag.js';
import { pwa, install, applyUpdate } from './pwa.js';
import { sync, flushQueue, discardFailed } from '../core/sync.js';
import { faNumber } from '../core/format.js';
import { confirmDialog } from './feedback.js';
import { workspaceApi } from '../api/workspace.js';

const ICONS = { '/': 'home', '/study': 'study', '/subjects': 'learning', '/quizzes': 'quiz', '/workspace': 'workspace', '/community': 'community', '/gamification': 'progress', '/admin': 'admin' };
// "Learning" is one destination with four pages; its link stays current on all of them.
const LEARNING = [['/subjects', 'subjects'], ['/assignments', 'assignments'], ['/exams', 'exams'], ['/resources', 'resources'], ['/review', 'review']];
const FOCUS = [[/^\/attempts\/[^/]+$/, '/quizzes'], [/^\/workspace\/focus$/, '/workspace']];

const under = (path, target) => (target === '/' ? path === '/' : path === target || path.startsWith(`${target}/`));

export function mountShell(root, { onLogout }) {
  const main = h('main', { id: 'main', class: 'main container', tabindex: '-1' });
  const banner = h('div', { class: 'banner', role: 'status', hidden: true }, fa.states.offline);
  const userMenu = h('div', { class: 'user-menu' });
  const updateBar = h('div', { class: 'banner banner--action', role: 'status', hidden: true }, h('span', {}, fa.pwa.updateReady),
    h('button', { type: 'button', class: 'btn', onClick: applyUpdate }, fa.pwa.reload));
  const queueText = h('span', {});
  const sendNow = h('button', { type: 'button', class: 'btn', onClick: () => { flushQueue(); } }, fa.offline.send);
  const dropFailed = h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => { if (await confirmDialog({ title: fa.offline.discardConfirm, danger: true })) { discardFailed(); } } }, fa.offline.discard);
  const queueBar = h('div', { class: 'banner banner--action', role: 'status', hidden: true }, queueText, sendNow, dropFailed);
  const renderQueue = ({ pending, failed, copied }) => {
    const parts = [];
    if (pending) { parts.push(`${faNumber(pending)} ${fa.offline.pending}`); }
    if (failed) { parts.push(`${faNumber(failed)} ${fa.offline.failed}`); }
    if (copied) { parts.push(fa.offline.copied); }
    queueText.textContent = parts.join(' · ');
    queueBar.hidden = parts.length === 0;
    sendNow.hidden = !pending;
    dropFailed.hidden = !failed;
  };
  const skip = h('a', { class: 'skip-link', href: '#main', onClick: (event) => { event.preventDefault(); main.focus(); } }, fa.app.skip);

  // Built once and shown or hidden with the signed-in role: the shell is mounted before loadMe() knows who is signed in.
  const adminLink = h('a', { href: '#/admin', 'data-nav': '/admin', hidden: true }, fa.nav.admin);
  const nav = h('nav', { class: 'site-nav', 'aria-label': fa.nav.main });
  const header = h('header', { class: 'site-header' });
  const more = h('button', { type: 'button', class: 'site-nav__more', 'aria-expanded': 'false' }, icon('more'), fa.nav.more);
  const setOpen = (open) => { header.classList.toggle('site-header--open', open); more.setAttribute('aria-expanded', String(open)); };
  more.addEventListener('click', () => setOpen(!header.classList.contains('site-header--open')));
  header.addEventListener('keydown', (event) => { if (event.key === 'Escape' && header.classList.contains('site-header--open')) { setOpen(false); more.focus(); } });

  const exit = h('a', { class: 'btn btn--ghost', href: '#/' }, fa.nav.exit);
  const focusBar = h('div', { class: 'focus-bar container', hidden: true }, exit);
  const learningTabs = h('nav', { class: 'sub-tabs container', 'aria-label': fa.nav.learning, hidden: true },
    LEARNING.map(([path, key]) => h('a', { href: `#${path}`, 'data-tab': path }, fa.nav[key])));
  const shell = h('div', { class: 'shell' });

  const renderUser = (state) => {
    adminLink.hidden = !(state.status === 'authenticated' && state.user?.role === 'admin');
    shell.classList.toggle('shell--anon', state.status !== 'authenticated' || state.user?.mustChangePassword === true);
    userMenu.replaceChildren();
    if (state.status !== 'authenticated' || state.user.mustChangePassword) { return; }
    append(userMenu, [h('a', { class: 'user-menu__name', href: '#/profile', 'data-tab': '/profile', 'aria-label': `${fa.profile.title}: ${state.user.displayName}` }, h('bdi', {}, state.user.displayName), state.user.role === 'admin' ? adminTag() : null),
      h('a', { href: '#/search', 'data-tab': '/search' }, fa.search.title),
      h('a', { href: '#/groups', 'data-tab': '/groups' }, fa.groups.title),
      h('a', { href: '#/suggestions', 'data-tab': '/suggestions' }, fa.nav.suggestions),
      pwa.get().installable ? h('button', { type: 'button', class: 'btn btn--ghost', onClick: install }, fa.pwa.install) : null,
      h('button', { type: 'button', class: 'btn btn--ghost', onClick: onLogout }, fa.nav.logout)]);
    updateNav();
  };

  // A quiet count on the workspace link: tasks for today and past their time. Refreshed at most once a minute.
  let remindedAt = 0;
  const remind = async () => {
    const state = auth.get();
    if (state.status !== 'authenticated' || state.user.mustChangePassword || Date.now() - remindedAt < 15000) { return; }
    remindedAt = Date.now();
    try {
      const { overdue, today } = await workspaceApi.reminders();
      const link = root.querySelector('[data-nav="/workspace"]');
      const count = overdue + today;
      if (count) { link.setAttribute('data-count', faNumber(count)); link.setAttribute('title', `${faNumber(count)} ${fa.planner.reminder}`); } else { link.removeAttribute('data-count'); link.removeAttribute('title'); }
    } catch { /* offline or not ready: the badge is only a hint */ }
  };

  const updateNav = () => {
    const path = (window.location.hash.replace(/^#/, '').split('?')[0].replace(/\/+$/, '') || '/');
    const learning = LEARNING.some(([target]) => under(path, target));
    for (const link of root.querySelectorAll('[data-nav]')) {
      const target = link.getAttribute('data-nav');
      const active = target === '/subjects' ? learning : under(path, target);
      if (active) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
    }
    for (const link of root.querySelectorAll('[data-tab]')) {
      if (under(path, link.getAttribute('data-tab'))) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
    }
    const focus = FOCUS.find(([pattern]) => pattern.test(path));
    shell.classList.toggle('shell--focus', Boolean(focus));
    focusBar.hidden = !focus;
    if (focus) { exit.setAttribute('href', `#${focus[1]}`); }
    learningTabs.hidden = !learning;
    setOpen(false);
    remind();
  };

  nav.append(
        h('div', { class: 'site-nav__links', role: 'list' },
          h('a', { href: '#/', 'data-nav': '/' }, fa.nav.home),
          h('a', { href: '#/study', 'data-nav': '/study' }, fa.nav.study),
          h('a', { href: '#/subjects', 'data-nav': '/subjects' }, fa.nav.learning),
          h('a', { href: '#/quizzes', 'data-nav': '/quizzes' }, fa.nav.quiz),
          h('a', { href: '#/workspace', 'data-nav': '/workspace' }, fa.nav.workspace),
          h('a', { href: '#/community', 'data-nav': '/community' }, fa.nav.community),
          h('a', { href: '#/gamification', 'data-nav': '/gamification' }, fa.nav.progress),
          h('a', { href: '#/assignments', 'data-nav': '/assignments' }, fa.nav.assignments),
          h('a', { href: '#/exams', 'data-nav': '/exams' }, fa.nav.exams),
          h('a', { href: '#/resources', 'data-nav': '/resources' }, fa.nav.resources),
          adminLink,
        ),
        userMenu);
  nav.append(more);
  for (const link of nav.querySelectorAll('[data-nav]')) {
    const name = ICONS[link.getAttribute('data-nav')];
    if (name) { link.prepend(icon(name)); }
  }
  header.append(h('a', { class: 'brand', href: '#/' }, h('span', { class: 'brand__mark', 'aria-hidden': 'true' }), h('bdi', {}, fa.app.name)), nav);
  shell.append(header, h('div', { class: 'shell__content' }, banner, updateBar, queueBar, focusBar, learningTabs, main,
    h('footer', { class: 'site-footer' }, h('div', { class: 'container' }, credit()))));
  root.replaceChildren(skip, shell);

  window.addEventListener('hashchange', updateNav);
  const setOffline = (offline) => { banner.hidden = !offline; announce(offline ? fa.states.offline : fa.states.online); };
  window.addEventListener('offline', () => setOffline(true));
  window.addEventListener('online', () => setOffline(false));
  if (navigator.onLine === false) { setOffline(true); }

  auth.subscribe(renderUser);
  pwa.subscribe((state) => { updateBar.hidden = !state.updateReady; renderUser(auth.get()); });
  sync.subscribe(renderQueue);
  renderUser(auth.get());
  updateNav();
  return { main };
}
