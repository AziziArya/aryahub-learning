import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDateTime } from '../../core/format.js';
import { workspaceApi } from '../../api/workspace.js';
import { emptyState } from '../../ui/feedback.js';
import { header, percent } from './workspace-common.js';
import { card, sectionHeader } from './common.js';

export const title = fa.workspace.progress;

export async function render({ query, go }) {
  const days = Math.min(90, Math.max(1, Number(query.days) || 7));
  const { progress } = await workspaceApi.progress(days);
  const recent = progress.recentActivity ?? [];
  return h('div', { class: 'student-page stack' },
    ...header(title, '', go),
    h('div', { class: 'filter-bar' }, ...[7, 14, 30, 90].map((n) => h('button', { type: 'button', class: `filter-chip ${days === n ? 'filter-chip--active' : ''}`, 'aria-pressed': String(days === n), onClick: () => go('/workspace/progress', { days: n }) }, `${faNumber(n)} ${fa.workspace.days}`))),
    h('section', { class: 'stats-grid' },
      card([h('p', { class: 'stat-card__label' }, fa.workspace.quizAttempts), h('strong', { class: 'stat-card__value' }, faNumber(progress.quizzes.attempts)), h('p', { class: 'stat-card__note' }, progress.quizzes.averagePercentage === null ? '—' : percent(progress.quizzes.averagePercentage))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.workspace.assignmentsCompleted), h('strong', { class: 'stat-card__value' }, faNumber(progress.assignments.completedInWindow))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.workspace.tasksCompleted), h('strong', { class: 'stat-card__value' }, faNumber(progress.tasks.completedInWindow))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.workspace.focusMinutes), h('strong', { class: 'stat-card__value' }, faNumber(progress.focus.minutes))], 'stat-card')
    ),
    h('section', { class: 'section card-grid' },
      card([sectionHeader(fa.workspace.tasks), h('p', { class: 'score' }, `${faNumber(progress.tasks.plannedCompleted)} / ${faNumber(progress.tasks.plannedInWindow)}`), h('p', { class: 'meta' }, `${fa.workspace.overdue}: ${faNumber(progress.tasks.overdue)}`)]),
      card([sectionHeader(fa.workspace.focus), h('p', { class: 'score' }, `${faNumber(progress.focus.sessionsCompleted)}`), h('p', { class: 'meta' }, `${fa.workspace.interrupted}: ${faNumber(progress.focus.interrupted)}`)]),
      card([sectionHeader(fa.workspace.xpWindow), h('p', { class: 'score' }, faNumber(progress.gamification.xpInWindow))])
    ),
    h('section', { class: 'section' },
      h('div', { class: 'section-header' }, h('h2', {}, fa.workspace.recentActivity)),
      recent.length ? h('ul', { class: 'activity-list' }, recent.map((item) => h('li', {},
        h('strong', {}, fa.workspace.events[item.event] ?? fa.workspace.lastActivity), h('span', { class: 'meta' }, item.at ? h('bdi', {}, formatDateTime(item.at)) : '')
      ))) : emptyState({ title: fa.workspace.noProgress, inline: true })
    )
  );
}
