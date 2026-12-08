import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime } from '../../core/format.js';
import { academicApi } from '../../api/academic.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge, assignmentState } from './common.js';

export const title = fa.academic.assignmentsTitle;

function filterLink(value, active, go) {
  const label = fa.academic.filters[value];
  return h('button', { type: 'button', class: `filter-chip ${active === value ? 'filter-chip--active' : ''}`, 'aria-pressed': active === value, onClick: () => go('/assignments', value === 'all' ? {} : { filter: value }) }, label);
}

function itemCard(item, go) {
  const [label, kind] = assignmentState(item.state);
  return card([
    h('div', { class: 'card__topline' }, statusBadge(label, kind)),
    h('h2', {}, h('a', { href: `#/assignments/${item.id}`, onClick: (e) => { e.preventDefault(); go(`/assignments/${item.id}`); } }, item.title)),
    item.description ? h('p', { class: 'keep-lines' }, item.description) : null,
    h('dl', { class: 'meta-list' },
      item.assignedAt ? h('div', {}, h('dt', {}, fa.academic.assignedAt), h('dd', {}, h('bdi', {}, formatDateTime(item.assignedAt)))) : null,
      item.dueAt ? h('div', {}, h('dt', {}, fa.academic.deadline), h('dd', {}, h('bdi', {}, formatDateTime(item.dueAt)))) : null,
    ),
  ]);
}

export async function render({ query, go }) {
  const active = query.filter ?? 'open';
  const { assignments, total, page, pageSize } = await academicApi.assignments({ filter: active, page: query.page ?? 1, pageSize: 25 });
  const pageCount = Math.max(1, Math.ceil(total / pageSize));
  const controls = h('div', { class: 'filter-bar', role: 'group', 'aria-label': fa.academic.filterLabel },
    filterLink('all', active, go), filterLink('open', active, go), filterLink('completed', active, go));
  const pagination = pageCount > 1 ? h('nav', { class: 'pagination', 'aria-label': 'صفحه‌بندی' },
    page > 1 ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/assignments', { filter: active, page: page - 1 }) }, 'صفحه قبل') : null,
    h('span', {}, `${page} / ${pageCount}`),
    page < pageCount ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/assignments', { filter: active, page: page + 1 }) }, 'صفحه بعد') : null,
  ) : null;
  return h('div', { class: 'student-page stack' },
    pageHeader(title, fa.academic.assignmentsIntro),
    controls,
    assignments.length ? h('div', { class: 'card-grid' }, assignments.map((x) => itemCard(x, go))) : emptyState({ title: fa.academic.noAssignments, inline: true }),
    pagination,
  );
}
