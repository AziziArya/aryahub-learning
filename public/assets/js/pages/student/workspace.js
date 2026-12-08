import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDateTime } from '../../core/format.js';
import { workspaceApi } from '../../api/workspace.js';
import { emptyState } from '../../ui/feedback.js';
import { header, taskCard, percent } from './workspace-common.js';
import { card, sectionHeader, statusBadge } from './common.js';

export const title = fa.workspace.title;

export async function render({ go }) {
  const { progress } = await workspaceApi.progress(7);
  const { tasks } = await workspaceApi.tasks({ status: 'open', page: 1, pageSize: 5 });
  const { goals } = await workspaceApi.goals({ status: 'active' });
  const current = (await workspaceApi.currentFocus()).session;
  return h('div', { class: 'student-page stack' },
    ...header(fa.workspace.title, fa.workspace.intro, go),
    h('section', { class: 'stats-grid' },
      card([h('p', { class: 'stat-card__label' }, fa.workspace.quizAttempts), h('strong', { class: 'stat-card__value' }, faNumber(progress.quizzes.attempts)), h('p', { class: 'stat-card__note' }, progress.quizzes.averagePercentage === null ? '—' : percent(progress.quizzes.averagePercentage))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.workspace.tasksCompleted), h('strong', { class: 'stat-card__value' }, faNumber(progress.tasks.completedInWindow))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.workspace.focusMinutes), h('strong', { class: 'stat-card__value' }, faNumber(progress.focus.minutes))], 'stat-card'),
      card([h('p', { class: 'stat-card__label' }, fa.workspace.xp), h('strong', { class: 'stat-card__value' }, faNumber(progress.gamification.xpInWindow))], 'stat-card')
    ),
    h('section', { class: 'section' },
      sectionHeader(fa.workspace.tasks, h('a', { class: 'link-button', href: '#/workspace/tasks', onClick: (e) => { e.preventDefault(); go('/workspace/tasks'); } }, fa.workspace.show)),
      tasks.length ? h('div', { class: 'card-grid' }, tasks.map((x) => taskCard(x, go))) : emptyState({ title: fa.workspace.noTasks, inline: true })
    ),
    h('section', { class: 'section' },
      sectionHeader(fa.workspace.goals, h('a', { class: 'link-button', href: '#/workspace/goals', onClick: (e) => { e.preventDefault(); go('/workspace/goals'); } }, fa.workspace.show)),
      goals.length ? h('div', { class: 'card-grid' }, goals.slice(0, 4).map((g) => card([
        statusBadge(fa.workspace.active, 'ok'), h('h3', {}, g.title),
        h('p', { class: 'progress-value' }, percent(g.progressPercent)),
        h('div', { class: 'progress-track' }, h('span', { class: 'progress-track__bar', vars: { '--progress': `${g.progressPercent}%` } })),
        h('p', { class: 'meta' }, `${fa.workspace.current}: ${faNumber(g.currentValue)} / ${faNumber(g.targetValue)} ${g.unit ?? ''}`)
      ]))) : emptyState({ title: fa.workspace.noGoals, inline: true })
    ),
    h('section', { class: 'section' },
      h('a', { class: 'btn btn--quiet', href: '#/study' }, fa.study.enter),
      sectionHeader(fa.workspace.focus, h('a', { class: 'link-button', href: '#/workspace/focus', onClick: (e) => { e.preventDefault(); go('/workspace/focus'); } }, fa.workspace.show)),
      current ? card([statusBadge(current.status === 'active' ? fa.workspace.inProgress : fa.workspace.pending, 'warn'), h('h3', {}, fa.workspace.focusTypes[current.timerType] ?? current.timerType), h('p', { class: 'score' }, formatSeconds(current.remainingSeconds)), h('p', { class: 'meta' }, `${fa.workspace.focusMinutes}: ${faNumber(Math.floor(current.focusSeconds / 60))}`)]) : emptyState({ title: fa.workspace.noCurrentFocus, inline: true })
    )
  );
}

function formatSeconds(s) {
  if (s === null || s === undefined) return '—';
  const m = Math.floor(s / 60); const sec = s % 60;
  return `${faNumber(m, { minimumIntegerDigits: 2 })}:${faNumber(sec, { minimumIntegerDigits: 2 })}`;
}
