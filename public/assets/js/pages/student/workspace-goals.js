import { confirmDialog } from '../../ui/feedback.js';
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDateTime, fromLocalInput } from '../../core/format.js';
import { workspaceApi } from '../../api/workspace.js';
import { emptyState } from '../../ui/feedback.js';
import { header, field, selectField, formSheet, percent, guard, localInput } from './workspace-common.js';
import { card, statusBadge } from './common.js';

export const title = fa.workspace.goals;

function goalForm(goal, go) {
  return formSheet(goal ? fa.workspace.edit : fa.workspace.newGoal, [
    field(fa.workspace.titleField, goal?.title ?? '', { name: 'title', maxlength: 200, required: true }),
    field(fa.workspace.description, goal?.description ?? '', { tag: 'textarea', name: 'description', maxlength: 2000 }),
    field(fa.workspace.target, goal?.targetValue ?? '', { name: 'targetValue', type: 'number', required: true }),
    field(fa.workspace.current, goal?.currentValue ?? 0, { name: 'currentValue', type: 'number' }),
    field(fa.workspace.unit, goal?.unit ?? '', { name: 'unit', maxlength: 40 }),
    field(fa.workspace.startAt, localInput(goal?.startAt), { name: 'startAt', type: 'datetime-local' }),
    field(fa.workspace.endAt, localInput(goal?.endAt), { name: 'endAt', type: 'datetime-local' }),
  ], async (fd) => {
    const iso = (v) => v ? fromLocalInput(v) : null;
    const body = { title: fd.get('title'), description: fd.get('description') || null, targetValue: Number(fd.get('targetValue')), currentValue: Number(fd.get('currentValue') || 0), unit: fd.get('unit') || null, startAt: iso(fd.get('startAt')), endAt: iso(fd.get('endAt')) };
    await (goal ? workspaceApi.updateGoal(goal.id, body) : workspaceApi.createGoal(body));
    go('/workspace/goals');
  });
}

export async function render({ query, go }) {
  const status = query.status ?? 'active';
  const data = await workspaceApi.goals({ status });
  if (query.new === '1') return h('div', { class: 'student-page stack' }, ...header(title, '', go), goalForm(null, go));
  const editing = query.edit ? data.goals.find((x) => x.id === query.edit) : null;
  if (editing) return h('div', { class: 'student-page stack' }, ...header(title, '', go), goalForm(editing, go));
  const controls = h('div', { class: 'filter-bar' },
    ...[['active', fa.workspace.active], ['completed', fa.workspace.completed], ['cancelled', fa.workspace.cancelled], ['expired', fa.workspace.expired]].map(([v, label]) => h('button', { type: 'button', class: `filter-chip ${status === v ? 'filter-chip--active' : ''}`, 'aria-pressed': String(status === v), onClick: () => go('/workspace/goals', { status: v }) }, label)),
    h('a', { class: 'btn', href: '#/workspace/goals?new=1', onClick: (e) => { e.preventDefault(); go('/workspace/goals', { new: 1 }); } }, fa.workspace.newGoal)
  );
  return h('div', { class: 'student-page stack' },
    ...header(title, '', go), controls,
    data.goals.length ? h('div', { class: 'card-grid' }, data.goals.map((goal) => card([
      h('div', { class: 'card__topline' }, statusBadge(fa.workspace[goal.status] ?? goal.status, goal.status === 'active' ? 'ok' : '')),
      h('h2', {}, goal.title),
      goal.description ? h('p', {}, goal.description) : null,
      h('p', { class: 'progress-value' }, percent(goal.progressPercent)),
      h('div', { class: 'progress-track' }, h('span', { class: 'progress-track__bar', vars: { '--progress': `${goal.progressPercent}%` } })),
      h('p', { class: 'meta' }, `${fa.workspace.current}: ${faNumber(goal.currentValue)} / ${faNumber(goal.targetValue)} ${goal.unit ?? ''}`),
      goal.endAt ? h('p', { class: 'meta' }, `${fa.workspace.endAt}: `, h('bdi', {}, formatDateTime(goal.endAt))) : null,
      h('div', { class: 'row' },
        h('button', { type: 'button', class: 'btn', onClick: () => go('/workspace/goals', { status, edit: goal.id }) }, fa.workspace.edit),
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: guard(async () => { if (await confirmDialog({ title: fa.workspace.deleteConfirm, danger: true })) { await workspaceApi.deleteGoal(goal.id); go('/workspace/goals', { status }); } }) }, fa.workspace.delete)
      )
    ]))) : emptyState({ title: fa.workspace.noGoals, inline: true })
  );
}
