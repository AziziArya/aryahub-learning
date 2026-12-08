// "+ quick add": one small sheet to write a task, a goal or a note without leaving the page. It uses the same requests as
// the full forms, which stay as they are. Enter saves; "save and add another" keeps the sheet open.
import { h, replaceChildrenOf } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { api } from '../core/api.js';
import { auth } from '../core/auth.js';
import { formatDate } from '../core/format.js';
import { messageFor } from '../core/errors.js';
import { saveOrQueue } from '../core/sync.js';
import { KINDS, quickBody } from '../core/quick-add.js';
import { workspaceApi } from '../api/workspace.js';
import { academicApi } from '../api/academic.js';
import { combobox } from './combobox.js';

const T = fa.quickAdd;
const W = fa.workspace;
const PAGES = { task: '/workspace/tasks', goal: '/workspace/goals', note: '/workspace/notes' };

/**
 * The button. `host` receives the dialog (the study room passes itself, so the sheet also shows in full screen).
 * @param {{kinds?: string[], className?: string, host?: () => Element, onSaved?: (kind: string) => void}} options
 */
export function quickAddButton({ kinds = KINDS, className = 'quick-add', host = () => document.body, onSaved = () => {} } = {}) {
  const button = h('button', { type: 'button', class: `btn btn--accent ${className}`, 'aria-haspopup': 'dialog', onClick: () => openSheet({ kinds, host: host(), onSaved, opener: button }) }, `+ ${T.button}`);
  return button;
}

function openSheet({ kinds, host, onSaved, opener }) {
  let kind = kinds[0];
  let due = '';
  let again = false;
  let busy = false;
  let subjects = [];
  const admin = auth.get().user?.role === 'admin';

  const input = (id, props) => h('input', { id, class: 'field__input', ...props });
  const labelled = (label, control, id = control.id) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), control);
  const chips = (name, options, selected, pick) => {
    const buttons = options.map(([value, text]) => h('button', { type: 'button', class: 'chip', 'aria-pressed': String(value === selected), onClick: (event) => {
      for (const other of buttons) { other.setAttribute('aria-pressed', String(other === event.currentTarget)); }
      pick(value);
    } }, text));
    return h('div', { class: 'chips', role: 'group', 'aria-label': name }, buttons);
  };

  const title = input('qa-title', { type: 'text', maxlength: '200', autocomplete: 'off', enterkeyhint: 'done' });
  const content = h('textarea', { id: 'qa-content', class: 'field__input', rows: '3', maxlength: '20000' });
  const priority = h('select', { id: 'qa-priority', class: 'field__input' }, ['normal', 'high', 'low'].map((p) => h('option', { value: p }, W[p])));
  const target = input('qa-target', { type: 'text', inputmode: 'decimal', maxlength: '10' });
  const unit = input('qa-unit', { type: 'text', maxlength: '40' });
  const date = input('qa-date', { type: 'date' });
  const dateText = h('p', { class: 'meta' });
  date.addEventListener('change', () => { dateText.textContent = date.value ? formatDate(`${date.value}T12:00:00Z`, { weekday: 'long', day: 'numeric', month: 'long' }) : ''; });
  const dateBox = h('div', { class: 'field', hidden: true }, h('label', { class: 'field__label', for: 'qa-date' }, T.date), date, dateText);

  // the administrator may type a new subject, as in the content forms; students choose from the list
  const combo = admin ? combobox({ id: 'qa-subject', rows: () => subjects, createText: (name) => `${T.newSubject} «${name}»`, newHint: (name) => `«${name}» ${T.willCreate}` }) : null;
  const select = admin ? null : h('select', { id: 'qa-subject', class: 'field__input' }, h('option', { value: '' }, '—'));
  const subjectBox = labelled(W.subject, admin ? combo.el : select, 'qa-subject');
  academicApi.subjects().then((d) => {
    subjects = d.subjects;
    select?.append(...subjects.map((s) => h('option', { value: s.id }, s.name)));
  }).catch(() => { /* offline: everything but the subject still works */ });

  const error = h('p', { class: 'field__error', role: 'alert' });
  const status = h('p', { class: 'meta', role: 'status' });
  const full = h('a', { class: 'link-button' }, T.full);
  const fields = h('div', { class: 'quick__fields' });
  const dueChips = h('div', {});

  const layout = () => {
    due = '';
    dateBox.hidden = true;
    replaceChildrenOf(dueChips, h('p', { class: 'field__label' }, kind === 'goal' ? W.endAt : W.dueAt),
      chips(W.dueAt, [['', T.noDate], ['today', T.today], ['tomorrow', T.tomorrow], ['pick', T.pick]], '', (value) => { due = value; dateBox.hidden = value !== 'pick'; }));
    replaceChildrenOf(fields,
      kind === 'goal' ? h('div', { class: 'quick__pair' }, labelled(T.target, target), labelled(W.unit, unit)) : null,
      kind === 'note' ? labelled(W.content, content) : [dueChips, dateBox],
      kind === 'task' ? labelled(W.priority, priority) : null,
      kind === 'goal' ? null : subjectBox);
    full.setAttribute('href', `#${PAGES[kind]}?new=1`);
  };

  const subjectId = async () => {
    if (kind === 'goal') { return null; }
    if (!admin) { return select.value || null; }
    const choice = combo.choice();
    if (choice.id || !choice.name) { return choice.id ?? null; }
    const { subject } = await api.post('/api/admin/subjects', { name: choice.name });
    subjects.push(subject);
    return subject.id;
  };

  const save = async () => {
    const values = { title: title.value, content: content.value, priority: priority.value, target: target.value, unit: unit.value, due, date: date.value };
    const check = quickBody(kind, values);
    if (check.error) {
      error.textContent = T.errors[check.error];
      ({ title, target, date })[check.field].focus();
      return;
    }
    const { body } = quickBody(kind, { ...values, subjectId: await subjectId() });
    let note = '';
    if (kind === 'goal') {
      await workspaceApi.createGoal(body);
    } else {
      try {
        if ((await saveOrQueue({ kind, body })).queued) { note = fa.offline.saved; }
      } catch (e) {
        // before the planner's migration a task cannot carry a subject: keep the task, say what was left out
        if (e?.code !== 'MIGRATION_PENDING' || !body.plan) { throw e; }
        delete body.plan;
        await saveOrQueue({ kind, body });
        note = T.noSubjectYet;
      }
    }
    onSaved(kind);
    status.textContent = `${T.saved[kind]} «${body.title}». ${note}`.trim();
    if (again) {
      for (const el of [title, content, target]) { el.value = ''; }
      title.focus();
    } else {
      toast(status.textContent, host);
      dialog.close();
    }
  };

  const form = h('form', { class: 'stack', novalidate: true, onSubmit: async (event) => {
    event.preventDefault();
    if (busy) { return; }
    busy = true;
    again = event.submitter?.value === 'again';
    error.textContent = '';
    status.textContent = '';
    try { await save(); } catch (e) { error.textContent = messageFor(e); }
    busy = false;
  } },
  kinds.length > 1 ? chips(T.kind, kinds.map((k) => [k, T.kinds[k]]), kind, (value) => { kind = value; error.textContent = ''; layout(); title.focus(); }) : null,
  labelled(W.titleField, title),
  fields,
  error,
  h('div', { class: 'button-row' },
    h('button', { type: 'submit', class: 'btn btn--accent', value: 'close' }, T.save),
    h('button', { type: 'submit', class: 'btn', value: 'again' }, T.saveMore)),
  status, full);

  const dialog = h('dialog', { class: 'quick', 'aria-labelledby': 'qa-heading' },
    h('div', { class: 'quick__top' }, h('h2', { id: 'qa-heading' }, T.button), h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => dialog.close() }, fa.common.close)),
    form);
  const leave = () => dialog.close();
  window.addEventListener('hashchange', leave);
  dialog.addEventListener('close', () => { window.removeEventListener('hashchange', leave); dialog.remove(); opener.focus(); });
  layout();
  host.append(dialog);
  dialog.showModal();
  title.focus();
}

function toast(text, host) {
  const el = h('p', { class: 'quick-toast', role: 'status' }, text);
  host.append(el);
  window.setTimeout(() => el.remove(), 4000);
}
