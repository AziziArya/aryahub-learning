import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime } from '../../core/format.js';
import { suggestionsApi } from '../../api/suggestions.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge } from './common.js';
import { field, selectField, guard } from './workspace-common.js';

export const title = fa.suggestions.title;

export async function render({ query, go }) {
  const t = fa.suggestions;
  const { suggestions } = await suggestionsApi.mine();
  const hasTarget = Boolean(query.id && t.targets[query.type] && query.type !== 'general');
  const form = h('form', { class: 'sheet sheet--wide stack', onSubmit: guard(async () => {
    const data = new FormData(form);
    const body = { kind: data.get('kind'), message: data.get('message'), targetType: hasTarget ? query.type : 'general' };
    if (hasTarget) { body.targetId = query.id; }
    await suggestionsApi.create(body);
    go('/suggestions', { sent: 1 });
  }) },
    h('p', { class: 'meta' }, `${t.about}: ${hasTarget ? `${t.targets[query.type]} (${t.thisItem})` : t.general}`),
    selectField(t.kind, 'kind', Object.entries(t.kinds), 'suggestion'),
    field(t.message, '', { tag: 'textarea', name: 'message', maxlength: 1000, required: true }),
    h('button', { type: 'submit', class: 'btn' }, t.send));
  return h('div', { class: 'student-page stack' },
    pageHeader(title, t.intro),
    query.sent ? h('p', { class: 'alert alert--ok', role: 'status' }, t.sent) : null,
    form,
    h('section', { class: 'section' }, h('h2', {}, t.mine),
      suggestions.length ? h('div', { class: 'card-grid' }, suggestions.map((s) => card([
        h('div', { class: 'card__topline' }, statusBadge(t.statuses[s.status] ?? s.status, s.status === 'applied' ? 'ok' : 'info'), statusBadge(t.kinds[s.kind] ?? s.kind)),
        h('h3', {}, s.targetTitle ?? t.targets[s.targetType]),
        h('p', { dir: 'auto' }, s.message),
        s.adminNote ? h('p', { class: 'meta', dir: 'auto' }, `${t.note}: ${s.adminNote}`) : null,
        h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(s.createdAt))),
      ]))) : emptyState({ title: t.none, inline: true })),
  );
}
