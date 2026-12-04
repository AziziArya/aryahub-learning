import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { workspaceApi } from '../../api/workspace.js';
import { emptyState } from '../../ui/feedback.js';
import { header, field, selectField, formSheet, pagination, taskCard } from './workspace-common.js';

export const title = fa.workspace.tasks;

function taskForm(task, go) {
  return formSheet(task ? fa.workspace.edit : fa.workspace.newTask, [
    field(fa.workspace.titleField, task?.title ?? '', { name: 'title', maxlength: 200, required: true }),
    field(fa.workspace.description, task?.description ?? '', { tag: 'textarea', name: 'description', maxlength: 5000 }),
    selectField(fa.workspace.priority, 'priority', [['low', fa.workspace.low], ['normal', fa.workspace.normal], ['high', fa.workspace.high]], task?.priority ?? 'normal'),
    field(fa.workspace.dueAt, task?.dueAt ? task.dueAt.slice(0, 16) : '', { name: 'dueAt', type: 'datetime-local' }),
  ], async (fd) => {
    const body = { title: fd.get('title'), description: fd.get('description') || null, priority: fd.get('priority'), dueAt: fd.get('dueAt') ? new Date(fd.get('dueAt')).toISOString() : null };
    await (task ? workspaceApi.updateTask(task.id, body) : workspaceApi.createTask(body));
    go('/workspace/tasks');
  });
}

function createSourceButton(type, id) {
  return h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => { await workspaceApi.taskFromSource({ sourceType: type, sourceId: id }); } }, `${fa.workspace.newTask}: ${fa.workspace[type]}`);
}

export async function render({ query, go }) {
  const active = query.status ?? 'open';
  const data = await workspaceApi.tasks({ status: active, due: query.due, sourceType: query.sourceType, page: query.page ?? 1, pageSize: 20 });
  const editing = query.edit ? data.tasks.find((x) => x.id === query.edit) : null;
  if (query.edit && editing) return h('div', { class: 'student-page stack' }, ...header(title, '', go), taskForm(editing, go));
  const controls = h('div', { class: 'filter-bar' },
    ...[['open', fa.workspace.open], ['pending', fa.workspace.pending], ['in_progress', fa.workspace.inProgress], ['completed', fa.workspace.completed], ['cancelled', fa.workspace.cancelled]].map(([v, label]) =>
      h('button', { type: 'button', class: `filter-chip ${active === v ? 'filter-chip--active' : ''}`, 'aria-pressed': active === v, onClick: () => go('/workspace/tasks', { status: v }) }, label)
    ),
    h('a', { class: 'btn', href: '#/workspace/tasks?new=1', onClick: (e) => { e.preventDefault(); go('/workspace/tasks', { new: 1 }); } }, fa.workspace.newTask)
  );
  if (query.new === '1') return h('div', { class: 'student-page stack' }, ...header(title, '', go), taskForm(null, go));
  return h('div', { class: 'student-page stack' },
    ...header(title, '', go), controls,
    data.tasks.length ? h('div', { class: 'card-grid' }, data.tasks.map((task) => taskCard(task, go,
      h('div', { class: 'row' },
        task.status !== 'completed' && task.status !== 'cancelled' ? h('button', { type: 'button', class: 'btn', onClick: async () => { await workspaceApi.updateTask(task.id, { status: 'completed' }); go('/workspace/tasks', { status: active }); } }, fa.workspace.completed) : null,
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go('/workspace/tasks', { edit: task.id }) }, fa.workspace.edit),
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => { if (window.confirm(fa.workspace.deleteConfirm)) { await workspaceApi.deleteTask(task.id); go('/workspace/tasks', { status: active }); } } }, fa.workspace.delete)
      )
    ))) : emptyState({ title: fa.workspace.noTasks }),
    pagination(data.page, data.pageSize, data.total, go, '/workspace/tasks', { status: active })
  );
}
