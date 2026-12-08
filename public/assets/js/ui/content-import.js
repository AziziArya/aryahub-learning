// Bulk entry: paste, preview with a line per problem, then import. The server does all the reading and checking.
import { h } from '../core/dom.js';
import { fa } from '../core/fa.js';
import { faNumber, formatDateTime } from '../core/format.js';
import { dayText } from '../core/jalali.js';
import { download } from '../core/api.js';
import { announce } from '../core/a11y.js';
import { messageFor } from '../core/errors.js';
import { buildContentPrompt } from '../core/content-ai.js';
import { adminApi } from '../api/admin.js';

const T = fa.bulkImport;
const field = (id, label, control) => h('div', { class: 'field' }, h('label', { class: 'field__label', for: id }, label), control);

export function importPanel({ entities, subjects }) {
  const kind = h('select', { id: 'i-kind', class: 'field__input' }, entities.map(([k, t]) => h('option', { value: k }, t)), h('option', { value: '' }, T.mixed));
  kind.value = 'assignments';
  const text = h('textarea', { id: 'i-text', class: 'field__input', rows: '10', dir: 'auto' });
  const status = h('select', { id: 'i-status', class: 'field__input' }, h('option', { value: 'published' }, fa.content.statuses.published), h('option', { value: 'draft' }, fa.content.statuses.draft));
  const onlyValid = h('input', { type: 'checkbox', id: 'i-only' });
  const message = h('p', { class: 'field__error', role: 'alert' });
  const report = h('div', { class: 'stack', 'aria-live': 'polite' });

  const body = () => ({ entity: kind.value || null, text: text.value, status: status.value });
  const fail = (error) => { message.textContent = messageFor(error); };
  const clear = () => { message.textContent = ''; report.replaceChildren(); };
  [kind, text, status].forEach((el) => el.addEventListener('input', clear));

  const line = (row, error) => `${T.row} ${faNumber(row.row)}: ${T.fields[error.field] ?? error.field} ${T.errors[error.code] ?? error.code}${error.value ? ` («${error.value}»)` : ''}`;

  const show = (data) => {
    const names = Object.fromEntries(entities);
    const run = h('button', { type: 'button', class: 'btn', onClick: async () => {
      run.disabled = true;
      message.textContent = '';
      try {
        const done = await adminApi.importContent({ ...body(), dryRun: false, onlyValid: onlyValid.checked });
        const said = `${faNumber(done.counts.created)} ${T.created}`;
        report.replaceChildren(h('p', { class: 'alert alert--ok' }, said));
        announce(said);
        text.value = '';
      } catch (error) { fail(error); run.disabled = false; }
    } }, T.run);
    run.disabled = data.counts.ready === 0;
    report.replaceChildren(
      h('p', {}, `${T.summary}: ${faNumber(data.counts.total)} · ${T.ready}: ${faNumber(data.counts.ready)} · ${T.invalid}: ${faNumber(data.counts.invalid)} · ${T.duplicate}: ${faNumber(data.counts.duplicate)}`),
      ...(data.newSubjects.length ? [h('p', { class: 'alert' }, `${T.newSubjects}: ${data.newSubjects.join('، ')}`)] : []),
      ...(data.newTopics.length ? [h('p', { class: 'alert' }, `${T.newTopics}: ${data.newTopics.join('، ')}`)] : []),
      ...(data.ignored.length ? [h('p', { class: 'alert alert--warn' }, `${T.ignored}: ${data.ignored.join('، ')}`)] : []),
      h('div', { class: 'table-wrap' }, h('table', {}, h('thead', {}, h('tr', {}, [T.row, T.kind, fa.content.title, fa.content.when, T.result].map((x) => h('th', {}, x)))),
        h('tbody', {}, data.rows.map((r) => h('tr', {}, h('td', {}, faNumber(r.row)), h('td', {}, names[r.entity]), h('td', {}, h('bdi', {}, r.title || '—')), h('td', {}, h('bdi', {}, r.date ? formatDateTime(r.date) : '—')),
          h('td', {}, r.errors.length ? h('ul', {}, r.errors.map((e) => h('li', { class: 'field__error' }, line(r, e)))) : (r.duplicate ? T.repeated : T.ok),
            r.newSubject ? h('div', { class: 'meta' }, `${T.newSubject}: `, h('bdi', {}, r.newSubject)) : null, r.newTopic ? h('div', { class: 'meta' }, `${T.newTopic}: `, h('bdi', {}, r.newTopic)) : null)))))),
      ...(data.counts.invalid ? [h('label', { class: 'check-row' }, onlyValid, T.onlyValid)] : []),
      h('div', { class: 'button-row' }, run));
  };

  const preview = h('button', { type: 'submit', class: 'btn' }, T.preview);
  const sample = h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => {
    try {
      const { blob, filename } = await download(`/api/admin/import/template/${kind.value || 'assignments'}`);
      const url = URL.createObjectURL(blob);
      const a = h('a', { href: url, download: filename });
      document.body.append(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch (error) { fail(error); }
  } }, T.sample);

  const promptText = h('textarea', { id: 'i-prompt', class: 'field__input', rows: '8', readonly: true, dir: 'auto' });
  promptText.value = buildContentPrompt({ today: dayText(new Date().toISOString()), subjects: subjects.map((s) => s.name) }, fa.contentAi.prompt);
  const said = h('span', { class: 'meta', role: 'status' });
  const ai = h('details', { class: 'form-grid' }, h('summary', {}, fa.contentAi.title), h('p', {}, fa.contentAi.intro), field('i-prompt', fa.contentAi.label, promptText),
    h('div', { class: 'button-row' }, h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => {
      try { await navigator.clipboard.writeText(promptText.value); said.textContent = fa.contentAi.copied; } catch { promptText.select(); said.textContent = fa.contentAi.manual; }
    } }, fa.contentAi.copy), said));

  const form = h('form', { class: 'form-grid', onSubmit: async (e) => {
    e.preventDefault();
    clear();
    preview.disabled = true;
    try { show(await adminApi.importContent({ ...body(), dryRun: true })); } catch (error) { fail(error); }
    preview.disabled = false;
  } }, h('h2', {}, fa.content.importTab), h('p', {}, T.intro), field('i-kind', T.kind, kind), field('i-text', T.text, text), field('i-status', T.status, status),
  h('div', { class: 'button-row' }, preview, sample), message);

  return h('div', { class: 'stack' }, form, report, ai);
}
