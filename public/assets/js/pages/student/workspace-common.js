import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime, faNumber } from '../../core/format.js';
import { pageHeader, card, statusBadge } from './common.js';

export function header(title, text, go) {
  return [
    pageHeader(title, text),
    h('nav', { class: 'workspace-tabs', 'aria-label': fa.nav.workspace },
      ...[
        ['/workspace', fa.workspace.title],
        ['/workspace/tasks', fa.workspace.tasks],
        ['/workspace/notes', fa.workspace.notes],
        ['/workspace/goals', fa.workspace.goals],
        ['/workspace/focus', fa.workspace.focus],
        ['/workspace/progress', fa.workspace.progress],
      ].map(([path, label]) => h('a', { href: `#${path}`, onClick: (e) => { e.preventDefault(); go(path); } }, label))
    ),
  ];
}

export function pagination(page, pageSize, total, go, path, query = {}) {
  const count = Math.max(1, Math.ceil(total / pageSize));
  if (count <= 1) return null;
  const q = (n) => ({ ...query, page: n });
  return h('nav', { class: 'pagination', 'aria-label': 'صفحه‌بندی' },
    page > 1 ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(path, q(page - 1)) }, 'صفحه قبل') : null,
    h('span', {}, `${faNumber(page)} / ${faNumber(count)}`),
    page < count ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(path, q(page + 1)) }, 'صفحه بعد') : null
  );
}

export function field(label, value = '', options = {}) {
  const input = h(options.tag ?? 'input', { class: 'field__input', name: options.name ?? '', type: options.type, value, maxlength: options.maxlength, required: options.required ?? false, placeholder: options.placeholder, dir: options.dir });
  if (options.tag === 'textarea') { input.textContent = value; input.setAttribute('rows', options.rows ?? '6'); }
  return h('div', { class: 'field' }, h('label', { class: 'field__label' }, label, options.required ? ' *' : ''), input);
}

export function selectField(label, name, options, selected) {
  return h('div', { class: 'field' }, h('label', { class: 'field__label', for: name }, label),
    h('select', { class: 'field__input', id: name, name }, options.map(([value, text]) => h('option', { value, selected: value === selected }, text))));
}

export function formSheet(title, children, onSubmit) {
  const form = h('form', { class: 'sheet sheet--wide stack', onSubmit: async (e) => { e.preventDefault(); await onSubmit(new FormData(form), form); } },
    h('h2', {}, title), ...children);
  return form;
}

export function sourceLabel(type) {
  return fa.workspace[type] ?? type ?? fa.workspace.manual;
}

export function taskStatus(status, overdue) {
  if (overdue) return [fa.workspace.overdue, 'bad'];
  const labels = { pending: [fa.workspace.pending, 'info'], in_progress: [fa.workspace.inProgress, 'warn'], completed: [fa.workspace.completed, 'ok'], cancelled: [fa.workspace.cancelled, ''] };
  return labels[status] ?? [status, ''];
}

export function taskCard(task, go, actions = null) {
  const [label, kind] = taskStatus(task.status, task.overdue);
  return card([
    h('div', { class: 'card__topline' }, statusBadge(label, kind), statusBadge(fa.workspace[task.priority] ?? task.priority)),
    h('h3', {}, task.title),
    task.description ? h('p', {}, task.description) : null,
    h('dl', { class: 'meta-list' },
      task.dueAt ? h('div', {}, h('dt', {}, fa.workspace.dueAt), h('dd', {}, h('bdi', {}, formatDateTime(task.dueAt)))) : null,
      h('div', {}, h('dt', {}, fa.workspace.source), h('dd', {}, sourceLabel(task.sourceType))),
    ),
    actions
  ]);
}

export function percent(value) {
  return `${faNumber(value, { maximumFractionDigits: 1 })}%`;
}
