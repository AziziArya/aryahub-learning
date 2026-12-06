import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { adminApi } from '../../api/admin.js';
import { messageFor } from '../../core/errors.js';
import { page, table, badge, date, actionButton } from './common.js';

export const title = fa.suggestions.adminTitle;

export async function render({ go }) {
  const t = fa.suggestions;
  const frame = (...body) => page(title, t.adminIntro, go, '/admin/suggestions', ...body);
  const failure = (error) => h('p', { class: 'alert alert--error', role: 'alert' }, messageFor(error));
  try {
    const d = await adminApi.suggestions({ page: 1, pageSize: 100 });
    const move = (x, status, label) => actionButton(label, async (e) => {
      const cell = e.currentTarget.parentElement;
      try { await adminApi.updateSuggestion(x.id, { status }); go('/admin/suggestions', { t: Date.now() }); }
      catch (error) { cell.append(failure(error)); }
    });
    const actions = (x) => h('div', { class: 'row' },
      x.status === 'new' ? move(x, 'accepted', t.accept) : null,
      x.status === 'accepted' ? move(x, 'applied', t.apply) : null,
      x.status === 'new' || x.status === 'accepted' ? move(x, 'rejected', t.reject) : null);
    const rows = (d.suggestions ?? []).map((x) => [
      t.targets[x.targetType] + (x.targetTitle ? `: ${x.targetTitle}` : ''), t.kinds[x.kind] ?? x.kind, h('span', { dir: 'auto' }, x.message),
      x.from?.displayName || '—', badge(t.statuses[x.status] ?? x.status), date(x.createdAt), actions(x),
    ]);
    return frame(rows.length ? table([t.about, t.kind, t.message, t.from, t.status, t.when, ''], rows) : h('p', {}, t.empty));
  } catch (error) {
    return frame(failure(error));
  }
}
