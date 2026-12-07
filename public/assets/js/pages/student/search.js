// One search over quizzes, resources, own notes and own tasks.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { groupsApi } from '../../api/groups.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card } from './common.js';
import { field } from './workspace-common.js';

export const title = fa.search.title;

const LINKS = {
  quizzes: (x) => `#/quizzes/${x.id}`,
  resources: (x) => `#/resources/${x.id}`,
  notes: (x) => `#/workspace/notes?edit=${x.id}`,
  tasks: (x) => `#/workspace/planner?view=all&q=${encodeURIComponent(x.title.slice(0, 100))}&status=${x.status === 'completed' || x.status === 'cancelled' ? x.status : 'open'}`,
};

export async function render({ query, go }) {
  const t = fa.search;
  const text = (query.q ?? '').trim();
  const form = h('form', { class: 'sheet stack', role: 'search', onSubmit: (event) => { event.preventDefault(); go('/search', { q: new FormData(form).get('q') }); } },
    field(t.label, text, { name: 'q', type: 'search', maxlength: 100, required: true }), h('button', { type: 'submit', class: 'btn' }, fa.workspace.search));
  const found = text.length >= 2 ? await groupsApi.search(text) : null;
  const groups = found ? Object.keys(LINKS).filter((key) => found[key].length) : [];
  return h('div', { class: 'student-page stack' },
    pageHeader(title, t.intro), form,
    found && !groups.length ? emptyState({ title: t.nothing, inline: true }) : null,
    groups.map((key) => card([h('h2', {}, t.kinds[key]), h('ul', { class: 'item-list' }, found[key].map((x) => h('li', {}, h('a', { href: LINKS[key](x), dir: 'auto' }, x.title))))])));
}
