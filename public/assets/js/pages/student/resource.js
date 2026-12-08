import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { academicApi } from '../../api/academic.js';
import { pageHeader, card, statusBadge, resourceTypeLabel, suggestLink } from './common.js';
import { fileList } from '../../ui/files.js';

export const title = fa.academic.detail;

export async function render({ params, go }) {
  const { resource } = await academicApi.resource(params.id);
  const sections = [];
  if (resource.quizzes?.length) sections.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.relatedQuizzes), h('ul', { class: 'plain-list' }, resource.quizzes.map((x) => h('li', {}, x.title)))));
  if (resource.assignments?.length) sections.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.relatedAssignments), h('ul', { class: 'plain-list' }, resource.assignments.map((x) => h('li', {}, x.title)))));
  if (resource.exams?.length) sections.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.relatedExams), h('ul', { class: 'plain-list' }, resource.exams.map((x) => h('li', {}, x.title)))));
  return h('div', { class: 'student-page stack' },
    h('button', { type: 'button', class: 'link-button', onClick: () => go('/resources') }, `‹ ${fa.academic.resourcesTitle}`),
    pageHeader(resource.title),
    suggestLink('resource', resource.id, go),
    card([
      h('div', { class: 'card__topline' }, statusBadge(resourceTypeLabel(resource.type), 'info')),
      resource.description ? h('p', {}, resource.description) : null,
      resource.externalUrl ? h('a', { class: 'btn', href: resource.externalUrl, target: '_blank', rel: 'noopener noreferrer' }, fa.academic.openResource) : null,
    ]),
    fileList(resource.files),
    ...sections,
  );
}
