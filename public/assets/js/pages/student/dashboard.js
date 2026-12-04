import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime, faNumber } from '../../core/format.js';
import { academicApi } from '../../api/academic.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, sectionHeader, statusBadge, assignmentState, examLabel } from './common.js';

export const title = fa.academic.dashboardTitle;

function assignmentCard(item, go) {
  const [label, kind] = assignmentState(item.state);
  return card([
    h('div', { class: 'card__topline' }, statusBadge(label, kind)),
    h('h3', {}, h('a', { href: `#/assignments/${item.id}`, onClick: (e) => { e.preventDefault(); go(`/assignments/${item.id}`); } }, item.title)),
    item.dueAt ? h('p', { class: 'meta' }, `${fa.academic.deadline}: `, h('bdi', {}, formatDateTime(item.dueAt))) : null,
  ]);
}

function examCard(item, go) {
  const [label, kind] = examLabel(item);
  return card([
    h('div', { class: 'card__topline' }, statusBadge(label, kind)),
    h('h3', {}, h('a', { href: `#/exams/${item.id}`, onClick: (e) => { e.preventDefault(); go(`/exams/${item.id}`); } }, item.title)),
    h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(item.examAt))),
  ]);
}

export async function render({ go }) {
  const { dashboard } = await academicApi.dashboard();
  const a = dashboard.assignments;
  const content = [
    pageHeader(fa.academic.dashboardTitle, fa.academic.dashboardIntro),
    h('section', { class: 'stats-grid', 'aria-label': 'خلاصه وضعیت یادگیری' },
      card([h('p', { class: 'stat-card__label' }, fa.academic.openAssignments), h('strong', { class: 'stat-card__value' }, faNumber(a.open.length))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.academic.completedCount), h('strong', { class: 'stat-card__value' }, faNumber(a.completed))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.academic.totalCount), h('strong', { class: 'stat-card__value' }, faNumber(a.total))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.academic.upcomingExams), h('strong', { class: 'stat-card__value' }, faNumber(dashboard.exams.length))], 'stat-card'),
    ),
    h('section', { class: 'section' },
      sectionHeader(fa.academic.openAssignments, h('a', { class: 'link-button', href: '#/assignments', onClick: (e) => { e.preventDefault(); go('/assignments'); } }, fa.academic.open)),
      a.open.length ? h('div', { class: 'card-grid' }, a.open.map((x) => assignmentCard(x, go))) : emptyState({ title: fa.academic.noAssignments }),
    ),
    h('section', { class: 'section' },
      sectionHeader(fa.academic.upcomingExams, h('a', { class: 'link-button', href: '#/exams', onClick: (e) => { e.preventDefault(); go('/exams'); } }, fa.academic.open)),
      dashboard.exams.length ? h('div', { class: 'card-grid' }, dashboard.exams.map((x) => examCard(x, go))) : emptyState({ title: fa.academic.noExams }),
    ),
    dashboard.openAttempts.length ? h('section', { class: 'section' },
      sectionHeader(fa.academic.inProgress),
      h('div', { class: 'card-grid' }, dashboard.openAttempts.map((x) => card([
        statusBadge(fa.academic.inProgress, 'warn'),
        h('h3', {}, x.title),
        h('p', { class: 'meta' }, `${fa.academic.submittedAt}: `, h('bdi', {}, formatDateTime(x.startedAt))),
      ])))
    ) : null,
    h('section', { class: 'section' },
      sectionHeader(fa.academic.recentResults, h('a', { class: 'link-button', href: '#/exams', onClick: (e) => { e.preventDefault(); go('/exams'); } }, fa.academic.open)),
      dashboard.recentResults.length ? h('div', { class: 'card-grid' }, dashboard.recentResults.map((x) => card([
        h('h3', {}, x.title),
        h('p', { class: 'score' }, h('strong', {}, `${faNumber(x.percentage, { maximumFractionDigits: 1 })}%`), ` ${fa.academic.percentage}`),
        h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(x.submittedAt))),
      ]))) : emptyState({ title: fa.academic.noRecentResults }),
    ),
  ];
  return h('div', { class: 'student-page stack' }, content);
}
