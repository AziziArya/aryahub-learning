import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { adminApi } from '../../api/admin.js';
import { messageFor } from '../../core/errors.js';
import { page, table, badge, date, actionButton } from './common.js';

export const title = fa.suggestions.adminTitle;

const PAGE_SIZE = 20;

export async function render({ query, go }) {
  const t = fa.suggestions;
  const status = t.statuses[query?.status] ? query.status : '';
  const current = Math.max(1, Math.floor(Number(query?.page)) || 1);
  const frame = (...body) => page(title, t.adminIntro, go, '/admin/suggestions', ...body);
  const failure = (error) => h('p', { class: 'alert alert--error', role: 'alert' }, messageFor(error));
  // The filter and the page number live in the address, so a reload or the back button keeps them.
  const show = (next, extra = {}) => go('/admin/suggestions', { ...(status ? { status } : {}), page: next, ...extra });

  const filter = h('select', { id: 'suggestion-status', class: 'field__input', onChange: (e) => go('/admin/suggestions', e.target.value ? { status: e.target.value } : {}) },
    h('option', { value: '', selected: status === '' }, t.all),
    Object.entries(t.statuses).map(([value, text]) => h('option', { value, selected: value === status }, text)));
  const filterField = h('div', { class: 'field' }, h('label', { class: 'field__label', for: 'suggestion-status' }, t.status), filter);

  try {
    const d = await adminApi.suggestions({ page: current, pageSize: PAGE_SIZE, status: status || null });
    const actions = (x) => {
      if (x.status !== 'new' && x.status !== 'accepted') { return h('span', { class: 'meta', dir: 'auto' }, x.adminNote ?? '—'); }
      const note = h('textarea', { class: 'field__input', rows: 2, maxlength: 500, dir: 'auto', 'aria-label': t.note }, x.adminNote ?? '');
      const result = h('div', { 'aria-live': 'polite' });
      const move = (next, label) => actionButton(label, async () => {
        result.replaceChildren();
        try { await adminApi.updateSuggestion(x.id, { status: next, note: note.value.trim() }); show(current, { t: Date.now() }); }
        catch (error) { result.append(failure(error)); }
      });
      return h('div', { class: 'stack' }, note,
        h('div', { class: 'button-row' },
          x.status === 'new' ? move('accepted', t.accept) : move('applied', t.apply),
          move('rejected', t.reject)),
        result);
    };
    const rows = (d.suggestions ?? []).map((x) => [
      t.targets[x.targetType] + (x.targetTitle ? `: ${x.targetTitle}` : ''), t.kinds[x.kind] ?? x.kind, h('span', { dir: 'auto' }, x.message),
      x.from?.displayName || '—', badge(t.statuses[x.status] ?? x.status), date(x.createdAt), actions(x),
    ]);
    const pages = Math.max(1, Math.ceil((d.total ?? 0) / PAGE_SIZE));
    return frame(filterField,
      rows.length ? table([t.about, t.kind, t.message, t.from, t.status, t.when, t.note], rows) : h('p', {}, t.empty),
      h('nav', { class: 'button-row', 'aria-label': t.paging },
        h('button', { type: 'button', class: 'btn btn--quiet', disabled: current <= 1, onClick: () => show(current - 1) }, fa.student.previous),
        h('span', { class: 'meta' }, `${faNumber(current)} / ${faNumber(pages)}`),
        h('button', { type: 'button', class: 'btn btn--quiet', disabled: current >= pages, onClick: () => show(current + 1) }, fa.student.next)));
  } catch (error) {
    return frame(failure(error));
  }
}
