import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { academicApi } from '../../api/academic.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, resourceCard } from './common.js';

export const title = fa.academic.resourcesTitle;

const types = ['pdf', 'presentation', 'document', 'image', 'link', 'text', 'other'];

export async function render({ query, go }) {
  const values = { q: query.q ?? '', type: query.type ?? '' };
  const { resources } = await academicApi.resources(values);
  const form = h('form', { class: 'filter-bar filter-bar--form', onSubmit: (e) => { e.preventDefault(); const data = new FormData(form); go('/resources', { q: String(data.get('q') ?? ''), type: String(data.get('type') ?? '') }); } },
    h('label', { class: 'field field--inline' }, h('span', { class: 'field__label' }, fa.academic.search), h('input', { class: 'field__input', name: 'q', type: 'search', placeholder: fa.academic.searchPlaceholder, value: values.q, maxlength: '100' })),
    h('label', { class: 'field field--inline' }, h('span', { class: 'field__label' }, fa.academic.resourceType), h('select', { class: 'field__input', name: 'type' }, h('option', { value: '' }, fa.academic.allTypes), ...types.map((x) => h('option', { value: x, selected: values.type === x }, fa.academic.resourceTypes[x])))),
    h('button', { type: 'submit', class: 'btn' }, fa.academic.search),
  );
  return h('div', { class: 'student-page stack' },
    pageHeader(title, fa.academic.resourcesIntro),
    form,
    resources.length ? h('div', { class: 'card-grid' }, resources.map((x) => resourceCard(x, go))) : emptyState({ title: fa.academic.noResources, inline: true }),
  );
}
