// Admin content: one quick form per kind (Enter saves and keeps the defaults), the list below it, and files for resources and assignments.
import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDate, formatDateTime } from '../../core/format.js';
import { isoFrom, dayText, timeText } from '../../core/jalali.js';
import { announce } from '../../core/a11y.js';
import { messageFor } from '../../core/errors.js';
import { adminApi } from '../../api/admin.js';
import { uploader, limitsText } from '../../ui/files.js';
import { importPanel } from '../../ui/content-import.js';
import { bulkBar } from '../../ui/content-bulk.js';
import { purgeDialog } from '../../ui/purge-dialog.js';
import { combobox } from '../../ui/combobox.js';
import { mergePanel } from '../../ui/subject-merge.js';
import { nameKey } from '../../core/names.js';
import { page, table, apiError } from './common.js';

export const title = 'مدیریت محتوای آموزشی';

const ENTITIES = [['subjects','درس‌ها'],['topics','موضوع‌ها'],['assignments','تکالیف'],['exams','امتحان‌ها'],['resources','منابع']];
const OWNER = { assignments: 'assignment', resources: 'resource' };
const named = (entity) => entity === 'subjects' || entity === 'topics';
const T = fa.content;

const field = (id, label, control, hint = null) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), control, hint ? h('span', { class: 'field__hint' }, hint) : null);
const input = (id, props = {}) => h('input', { id, class: 'field__input', type: 'text', ...props });
const select = (id, options, value) => { const s = h('select', { id, class: 'field__input' }, options.map(([v, t]) => h('option', { value: v }, t))); if (value) { s.value = value; } return s; };

const picker = (id, rows, create) => combobox({ id, rows, createText: (name) => `${create} «${name}»`, newHint: (name) => `«${name}» ${T.willCreate}` });

function form(entity, state, item, done) {
  const editing = Boolean(item?.id);
  const keep = item ?? state.defaults[entity] ?? {};   // an item without an id is a copy: filled in, saved as new
  const status = h('p', { class: 'field__error', role: 'alert' });
  const controls = {};
  const rows = [];
  const add = (key, label, control, hint) => { controls[key] = control; rows.push(field(`c-${key}`, label, control, hint)); };

  const titleKey = named(entity) ? 'name' : 'title';
  add(titleKey, named(entity) ? T.name : T.title, input(`c-${titleKey}`, { required: true, maxlength: named(entity) ? '150' : '200', autocomplete: 'off', value: item?.[titleKey] ?? '' }));
  let subject = null;
  let topic = null;
  if (entity !== 'subjects') {
    subject = picker('c-subject', () => state.subjects, T.createSubject);
    subject.set(keep.subjectId);
    rows.push(field('c-subject', T.subject, subject.el, T.subjectHint));
    if (entity !== 'topics') {
      // topics of the typed subject; with no subject, those under the general one
      const under = () => { const key = nameKey(subject.input.value) || nameKey(T.general); return state.subjects.find((s) => nameKey(s.name) === key)?.id; };
      topic = picker('c-topic', () => state.topics.filter((t) => t.subjectId === under()), T.createTopic);
      topic.set(keep.topicId);
      rows.push(field('c-topic', T.topic, topic.el, T.topicGeneral));
    }
  }
  if (entity === 'assignments' || entity === 'exams') {
    const key = entity === 'exams' ? 'examAt' : 'dueAt';
    add('date', entity === 'exams' ? T.date : T.dueDate, input('c-date', { dir: 'ltr', inputmode: 'numeric', value: dayText(keep[key]), required: entity === 'exams' }), T.dateHint);
    add('time', T.time, input('c-time', { dir: 'ltr', value: timeText(keep[key]), placeholder: entity === 'exams' ? '08:00' : '23:59' }));
  }
  if (entity === 'exams') { add('durationMinutes', T.duration, input('c-durationMinutes', { type: 'number', min: '1', max: '1440', value: keep.durationMinutes ?? '' })); }
  if (entity === 'resources') {
    add('resourceType', T.type, select('c-resourceType', Object.entries(T.types), keep.resourceType ?? 'link'));
    add('externalUrl', T.url, input('c-externalUrl', { type: 'url', dir: 'ltr', value: item?.externalUrl ?? '' }));
  }
  add('description', T.description, h('textarea', { id: 'c-description', class: 'field__input', rows: '3' }, item?.description ?? ''));
  add('status', T.status, select('c-status', (named(entity) ? ['active', 'archived'] : ['published', 'draft', 'archived']).map((v) => [v, T.statuses[v]]), keep.status ?? (named(entity) ? 'active' : 'published')));

  const body = h('form', { class: 'filter-bar--form form-grid', novalidate: true });
  const files = OWNER[entity] ? uploader({ ownerType: OWNER[entity], ownerId: item?.id ?? null, pasteTarget: body }) : null;
  const submit = h('button', { type: 'submit', class: 'btn' }, T.save);
  body.append(h('h2', {}, editing ? `${T.editing}: ${item[titleKey]}` : (item ? `${T.copied}: ${item[titleKey]}` : T.newItem)), ...rows, ...(files ? [files.el] : []), h('p', { class: 'meta' }, T.keys), status,
    h('div', { class: 'button-row' }, submit, item ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => done(null) }, T.cancel) : null));
  controls.description.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); body.requestSubmit(); } });

  body.addEventListener('submit', async (e) => {
    e.preventDefault();
    status.textContent = '';
    const value = (key) => controls[key].value.trim();
    const data = { [titleKey]: value(titleKey), description: value('description') || null, status: value('status') };
    if (data[titleKey] === '') { status.textContent = fa.validation.required; controls[titleKey].focus(); return; }
    if (subject) {
      const chosen = subject.choice();
      if (chosen.id) { data.subjectId = chosen.id; } else { data.subjectName = chosen.name ?? (entity === 'topics' ? T.general : null); }
    }
    if (topic) { const chosen = topic.choice(); if (chosen.id) { data.topicId = chosen.id; } else { data.topicName = chosen.name; } }
    if (controls.date) {
      const key = entity === 'exams' ? 'examAt' : 'dueAt';
      if (value('date') === '') {
        if (entity === 'exams') { status.textContent = T.needDate; controls.date.focus(); return; }
        data[key] = null;
      } else {
        data[key] = isoFrom(value('date'), value('time'), entity === 'exams' ? '08:00' : '23:59');
        if (!data[key]) { status.textContent = T.badDate; controls.date.focus(); return; }
      }
    }
    if (controls.durationMinutes) { data.durationMinutes = value('durationMinutes') === '' ? null : Number(value('durationMinutes')); }
    if (entity === 'resources') {
      data.resourceType = value('resourceType');
      data.externalUrl = value('externalUrl') || null;
      if (!editing && !data.externalUrl && files.count() > 0) {
        data.hasFile = true;
        const extension = files.first().name.split('.').pop().toLowerCase();
        const guess = { pdf: 'pdf', png: 'image', jpg: 'image', jpeg: 'image', webp: 'image', pptx: 'presentation', docx: 'document', xlsx: 'document', txt: 'document' };
        data.resourceType = guess[extension] ?? 'other';
      }
    }
    submit.disabled = true;
    try {
      const result = editing ? await adminApi.updateContent(entity, item.id, data) : await adminApi.createContent(entity, data);
      const saved = result[entity.slice(0, -1)];
      const complete = files ? await files.flush(saved.id) : true;
      state.defaults[entity] = { ...saved, id: undefined };
      announce(T.saved);
      done(complete ? null : saved);   // a file that failed keeps the item open so it can be sent again
    } catch (error) {
      status.textContent = messageFor(error);
      submit.disabled = false;
    }
  });
  return body;
}

export async function render({ go }) {
  const state = { subjects: [], topics: [], defaults: {} };
  const tabs = h('div', { class: 'filter-bar' });
  const body = h('div', { class: 'stack' });

  async function load(id, item = null) {
    tabs.replaceChildren(...ENTITIES.map(([k, t]) => h('button', { type: 'button', class: `filter-chip ${k === id ? 'filter-chip--active' : ''}`, 'aria-pressed': k === id ? 'true' : 'false', onClick: () => load(k) }, t)),
      h('button', { type: 'button', class: `filter-chip ${id === 'import' ? 'filter-chip--active' : ''}`, 'aria-pressed': id === 'import' ? 'true' : 'false', onClick: () => load('import') }, T.importTab));
    try {
      if (id === 'import') { body.replaceChildren(importPanel({ entities: ENTITIES, subjects: (await adminApi.content('subjects')).subjects })); return; }
      const d = await adminApi.content(id);
      const rows = d[id] || [];
      const key = named(id) ? 'name' : 'title';
      state.subjects = id === 'subjects' ? rows : (await adminApi.content('subjects')).subjects;
      state.topics = id === 'topics' ? rows : (await adminApi.content('topics')).topics;
      const quick = form(id, state, item, (next) => load(id, next));
      const when = (x) => (id === 'exams' ? formatDateTime(x.examAt) : (id === 'assignments' ? (x.dueAt ? formatDateTime(x.dueAt) : '—') : (x.createdAt ? formatDate(x.createdAt) : '—')));
      const bulk = bulkBar({ entity: id, onDone: () => load(id) });
      const merge = id === 'subjects' ? mergePanel({ subjects: rows, onDone: () => load(id) }) : null;
      body.replaceChildren(quick, h('h2', {}, T.list), rows.length === 0 ? h('p', {}, T.empty) : bulk.el, rows.length === 0 ? '' : table([T.title, T.status, T.when, ''], rows.map((x) => [
        h('label', { class: 'check-row' }, bulk.checkbox(x.id, x[key]), h('bdi', {}, x[key] || '—')), T.statuses[x.status] ?? x.status, h('bdi', {}, when(x)),
        h('div', { class: 'button-row' }, h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => load(id, x) }, T.edit),
          id === 'assignments' || id === 'exams' ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => load(id, { ...x, id: undefined }) }, T.copy) : null,
          id === 'topics' ? null : h('button', { type: 'button', class: 'btn btn--quiet btn--delete', onClick: () => purgeDialog({ entity: id, ids: [x.id], onDone: () => load(id) }).catch((e) => body.prepend(apiError(e))) }, fa.purge.button)),
      ])), ...(merge ? [merge] : []), ...(id === 'resources' ? [await limitsPanel()] : []));
      quick.querySelector('input').focus({ preventScroll: !item });
    } catch (e) {
      body.replaceChildren(apiError(e));
    }
  }

  async function limitsPanel() {
    const { limits } = await adminApi.files();
    if (!limits.available) { return h('p', { class: 'alert alert--warn' }, fa.files.pending); }
    const max = input('l-max', { type: 'number', min: '1', max: '200', value: String(Math.round(limits.appMaxFile / 1048576)) });
    const quota = input('l-quota', { type: 'number', min: '10', max: '20000', value: String(Math.round(limits.quota / 1048576)) });
    const status = h('p', { class: 'meta', role: 'status' });
    const panel = h('form', { class: 'filter-bar--form form-grid', onSubmit: async (e) => {
      e.preventDefault();
      try { await adminApi.fileLimits({ maxFileMb: Number(max.value), quotaMb: Number(quota.value) }); await load('resources'); } catch (error) { status.textContent = messageFor(error); }
    } }, h('h2', {}, fa.files.limitsTitle), ...limitsText(limits), limits.settingsAvailable ? [field('l-max', fa.files.maxMb, max), field('l-quota', fa.files.quotaMb, quota), h('button', { type: 'submit', class: 'btn' }, fa.files.save)] : null, status);
    return panel;
  }

  await load('assignments');
  return page(title, T.intro, go, '/admin/content', tabs, body);
}
