import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime } from '../../core/format.js';
import { academicApi } from '../../api/academic.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge, examLabel } from './common.js';

export const title = fa.academic.examsTitle;

function itemCard(item, go) {
  const [label, kind] = examLabel(item);
  return card([
    h('div', { class: 'card__topline' }, statusBadge(label, kind)),
    h('h2', {}, h('a', { href: `#/exams/${item.id}`, onClick: (e) => { e.preventDefault(); go(`/exams/${item.id}`); } }, item.title)),
    item.description ? h('p', { class: 'keep-lines' }, item.description) : null,
    h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(item.examAt)), item.durationMinutes !== null ? ` · ${item.durationMinutes} ${fa.academic.minutes}` : ''),
  ]);
}

export async function render({ query, go }) {
  const active = query.when ?? 'upcoming';
  const { exams } = await academicApi.exams({ when: active });
  return h('div', { class: 'student-page stack' },
    pageHeader(title, fa.academic.examsIntro),
    h('div', { class: 'filter-bar', role: 'group', 'aria-label': fa.academic.filterLabel },
      ...['upcoming', 'past', 'all'].map((x) => h('button', { type: 'button', class: `filter-chip ${active === x ? 'filter-chip--active' : ''}`, 'aria-pressed': active === x, onClick: () => go('/exams', { when: x }) }, fa.academic.filters[x])),
    ),
    exams.length ? h('div', { class: 'card-grid' }, exams.map((x) => itemCard(x, go))) : emptyState({ title: fa.academic.noExams, inline: true }),
  );
}
