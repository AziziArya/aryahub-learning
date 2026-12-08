// Optional housekeeping on the subjects tab: fold one subject into another.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { announce } from '../core/a11y.js';
import { messageFor } from '../core/errors.js';
import { adminApi } from '../api/admin.js';
import { confirmDialog } from './feedback.js';

const T = fa.merge;

export function mergePanel({ subjects, onDone }) {
  if (subjects.length < 2) { return null; }
  const select = (id) => h('select', { id, class: 'field__input' }, h('option', { value: '' }, '—'),
    subjects.map((s) => h('option', { value: s.id }, s.status === 'archived' ? `${s.name} (${fa.content.statuses.archived})` : s.name)));
  const from = select('m-from');
  const into = select('m-into');
  const message = h('p', { class: 'field__error', role: 'alert' });
  const field = (id, label, control) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), control);
  return h('form', { class: 'form-grid', onSubmit: async (e) => {
    e.preventDefault();
    message.textContent = '';
    if (!from.value || !into.value || from.value === into.value) { message.textContent = T.pick; return; }
    const names = `${from.selectedOptions[0].textContent} ← ${into.selectedOptions[0].textContent}`;
    if (!await confirmDialog({ title: T.confirmTitle, text: `${T.intro} (${names})`, confirm: T.run, danger: true })) { return; }
    try { await adminApi.mergeSubject(from.value, into.value); announce(T.done); onDone(); } catch (error) { message.textContent = messageFor(error); }
  } }, h('h2', {}, T.title), h('p', {}, T.intro), field('m-from', T.from, from), field('m-into', T.into, into), h('button', { type: 'submit', class: 'btn btn--quiet' }, T.run), message);
}
