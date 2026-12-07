// The admin's weekly challenge, shown on the dashboard and the progress page.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { faNumber, formatDateTime } from '../core/format.js';

export function weeklyCard(challenge) {
  if (!challenge) { return null; }
  const t = fa.weekly;
  return h('section', { class: 'card card--ribbon' },
    h('h2', {}, t.title),
    h('p', { dir: 'auto' }, challenge.title),
    h('p', { class: 'meta' }, `${challenge.ended ? t.ended : t.until}: `, h('bdi', {}, formatDateTime(challenge.endAt))),
    challenge.mine ? h('p', {}, `${t.mine}: ${faNumber(challenge.mine.percentage)}٪`) : null,
    challenge.top.length ? h('ol', {}, challenge.top.slice(0, 5).map((r) => h('li', {}, h('bdi', {}, r.name), `: ${faNumber(r.percentage)}٪`))) : null,
    challenge.ended || challenge.mine ? null : h('a', { class: 'btn', href: `#/quizzes/${challenge.quizId}` }, t.take),
    h('details', { class: 'transparency' }, h('summary', {}, h('span', {}, t.recordShort), ' ', h('span', { class: 'transparency__more' }, fa.academic.detail)), h('p', {}, t.recordDetail)));
}
