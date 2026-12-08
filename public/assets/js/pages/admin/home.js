// The administrator's home: where to go, and what is waiting. Only existing admin endpoints; each part fails on its own.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { messageFor } from '../../core/errors.js';
import { adminApi } from '../../api/admin.js';
import { badge, date } from './common.js';

const T = fa.adminHome;
export const title = T.title;

const SHORTCUTS = [['/admin/content', 'content'], ['/admin/quizzes', 'quizzes'], ['/quiz-ai', 'newQuiz'], ['/admin/users', 'users'], ['/admin/moderation', 'moderation'],
  ['/admin/challenges', 'challenges'], ['/admin/analytics', 'analytics'], ['/admin/export', 'export']];

const section = (heading, href, body) => h('section', { class: 'section' },
  h('div', { class: 'section-header' }, h('h2', {}, heading), h('a', { class: 'link-button', href: `#${href}` }, T.all)), body);
const list = (items, empty) => (items.length ? h('ul', { class: 'item-list' }, items) : h('p', { class: 'meta' }, empty));
const part = (result, draw) => (result.status === 'fulfilled' ? draw(result.value) : h('p', { class: 'alert alert--warn' }, messageFor(result.reason)));

export async function render() {
  const [status, suggestions, moderation] = await Promise.allSettled([
    adminApi.siteStatus(), adminApi.suggestions({ page: 1, pageSize: 5, status: 'new' }), adminApi.moderation()]);
  return h('div', { class: 'stack' },
    h('header', { class: 'page-header' }, h('h1', {}, T.title), h('p', { class: 'page-header__text' }, T.intro)),
    h('section', { class: 'section' }, h('h2', {}, T.shortcuts),
      h('div', { class: 'button-row' }, SHORTCUTS.map(([path, key]) => h('a', { class: 'btn btn--quiet', href: `#${path}` }, T.links[key])))),
    section(T.pending, '/admin/moderation', part(moderation, (m) => h('div', {},
      h('p', { class: 'meta' }, `${T.count}: ${faNumber(m.queue.length)}`),
      list(m.queue.slice(0, 5).map((x) => h('li', {}, h('bdi', {}, x.title), h('span', { class: 'meta' }, date(x.submittedAt)))), T.noPending)))),
    section(T.suggestions, '/admin/suggestions', part(suggestions, (s) => h('div', {},
      h('p', { class: 'meta' }, `${T.count}: ${faNumber(s.total)}`),
      list(s.suggestions.map((x) => h('li', {}, h('bdi', {}, x.message), h('span', { class: 'meta' }, h('bdi', {}, x.from?.displayName ?? '—'), ' · ', date(x.createdAt)))), T.noSuggestions)))),
    section(T.errors, '/admin/status', part(status, (d) => list(d.errors.slice(0, 5).map((x) => h('li', {},
      badge(x.level, x.level === 'error' ? 'bad' : 'warn'), h('bdi', { dir: 'ltr' }, x.message), h('span', { class: 'meta' }, date(x.at)))), T.noErrors))));
}
