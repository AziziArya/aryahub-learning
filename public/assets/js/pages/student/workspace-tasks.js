import { confirmDialog } from '../../ui/feedback.js';
import { fromLocalInput } from '../../core/format.js';
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { workspaceApi } from '../../api/workspace.js';
import { emptyState } from '../../ui/feedback.js';
import { header, field, selectField, formSheet, pagination, taskCard, guard, localInput, savedOffline } from './workspace-common.js';
import { saveOrQueue } from '../../core/sync.js';

export const title = fa.workspace.tasks;

function taskForm(task, go) {
  return formSheet(task ? fa.workspace.edit : fa.workspace.newTask, [
    field(fa.workspace.titleField, task?.title ?? '', { name: 'title', maxlength: 200, required: true }),
    field(fa.workspace.description, task?.description ?? '', { tag: 'textarea', name: 'description', maxlength: 5000 }),
    selectField(fa.workspace.priority, 'priority', [['low', fa.workspace.low], ['normal', fa.workspace.normal], ['high', fa.workspace.high]], task?.priority ?? 'normal'),
    field(fa.workspace.dueAt, localInput(task?.dueAt), { name: 'dueAt', type: 'datetime-local' }),
  ], async (fd, form) => {
    const body = { title: fd.get('title'), description: fd.get('description') || null, priority: fd.get('priority'), dueAt: fromLocalInput(fd.get('dueAt')) };
    const { queued } = await saveOrQueue({ kind: 'task', targetId: task?.id, body, base: task?.updatedAt });
    if (queued) { savedOffline(form); } else { go('/workspace/tasks'); }
  });
}

export async function render({ query, go }) {
  const active = query.status ?? 'open';
  // A new task needs nothing from the server, so the form also opens without a connection.
  if (query.new === '1') return h('div', { class: 'student-page stack' }, ...header(title, '', go), taskForm(null, go));
  const data = await workspaceApi.tasks({ status: active, due: query.due, sourceType: query.sourceType, page: query.page ?? 1, pageSize: 20 });
  const editing = query.edit ? data.tasks.find((x) => x.id === query.edit) : null;
  if (query.edit && editing) return h('div', { class: 'student-page stack' }, ...header(title, '', go), taskForm(editing, go));
  const controls = h('div', { class: 'filter-bar' },
    ...[['open', fa.workspace.open], ['pending', fa.workspace.pending], ['in_progress', fa.workspace.inProgress], ['completed', fa.workspace.completed], ['cancelled', fa.workspace.cancelled]].map(([v, label]) =>
      h('button', { type: 'button', class: `filter-chip ${active === v ? 'filter-chip--active' : ''}`, 'aria-pressed': active === v, onClick: () => go('/workspace/tasks', { status: v }) }, label)
    ),
    h('a', { class: 'btn', href: '#/workspace/tasks?new=1', onClick: (e) => { e.preventDefault(); go('/workspace/tasks', { new: 1 }); } }, fa.workspace.newTask)
  );
  return h('div', { class: 'student-page stack' },
    ...header(title, '', go), controls,
    data.tasks.length ? h('div', { class: 'card-grid' }, data.tasks.map((task) => taskCard(task, go,
      h('div', { class: 'row' },
        task.status !== 'completed' && task.status !== 'cancelled' ? h('button', { type: 'button', class: 'btn', onClick: guard(async () => { const { queued } = await saveOrQueue({ kind: 'task', targetId: task.id, body: { status: 'completed' } }); if (!queued) { go('/workspace/tasks', { status: active }); } }) }, fa.workspace.completed) : null,
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/workspace/tasks', { status: active, page: data.page, edit: task.id }) }, fa.workspace.edit),
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: guard(async () => { if (await confirmDialog({ title: fa.workspace.deleteConfirm, danger: true })) { await workspaceApi.deleteTask(task.id); go('/workspace/tasks', { status: active }); } }) }, fa.workspace.delete)
      )
    ))) : emptyState({ title: fa.workspace.noTasks, inline: true }),
    pagination(data.page, data.pageSize, data.total, go, '/workspace/tasks', { status: active })
  );
}
