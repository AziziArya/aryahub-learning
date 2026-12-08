import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime } from '../../core/format.js';
import { academicApi } from '../../api/academic.js';
import { pageHeader, card, statusBadge, examLabel, resourceCard, quizLink, suggestLink } from './common.js';

export const title = fa.academic.detail;

export async function render({ params, go }) {
  const { exam } = await academicApi.exam(params.id);
  const [label, kind] = examLabel(exam);
  const sections = [];
  if (exam.resources?.length) sections.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.resourcesTitle), h('div', { class: 'card-grid' }, exam.resources.map((x) => resourceCard(x, go)))));
  if (exam.assignments?.length) sections.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.assignmentsTitle), h('ul', { class: 'plain-list' }, exam.assignments.map((x) => h('li', {}, x.title)))));
  if (exam.quizzes?.length) sections.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.relatedQuizzes), h('ul', { class: 'plain-list' }, exam.quizzes.map((x) => h('li', {}, quizLink(x, go))))));
  return h('div', { class: 'student-page stack' },
    h('button', { type: 'button', class: 'link-button', onClick: () => go('/exams') }, `‹ ${fa.academic.examsTitle}`),
    pageHeader(exam.title),
    suggestLink('exam', exam.id, go),
    card([
      h('div', { class: 'card__topline' }, statusBadge(label, kind)),
      exam.description ? h('p', { class: 'keep-lines' }, exam.description) : null,
      h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(exam.examAt)), exam.durationMinutes !== null ? ` · ${exam.durationMinutes} ${fa.academic.minutes}` : ''),
      exam.past ? null : h('p', {}, exam.daysRemaining === 0 ? fa.academic.examStates.today : `${fa.academic.daysRemaining}: ${exam.daysRemaining}`),
    ]),
    ...sections,
  );
}
