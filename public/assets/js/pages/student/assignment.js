import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { formatDateTime } from '../../core/format.js';
import { academicApi } from '../../api/academic.js';
import { pageHeader, card, statusBadge, assignmentState, resourceCard, quizLink, suggestLink } from './common.js';
import { fileList } from '../../ui/files.js';

export const title = fa.academic.detail;

export async function render({ params, go }) {
  const { assignment } = await academicApi.assignment(params.id);
  const [label, kind] = assignmentState(assignment.state);
  const related = [];
  if (assignment.resources?.length) related.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.resourcesTitle), h('div', { class: 'card-grid' }, assignment.resources.map((x) => resourceCard(x, go)))));
  if (assignment.quizzes?.length) related.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.relatedQuizzes), h('ul', { class: 'plain-list' }, assignment.quizzes.map((x) => h('li', {}, quizLink(x, go))))));
  if (assignment.exams?.length) related.push(h('section', { class: 'section' }, h('h2', {}, fa.academic.relatedExams), h('ul', { class: 'plain-list' }, assignment.exams.map((x) => h('li', {}, x.title)))));
  return h('div', { class: 'student-page stack' },
    h('button', { type: 'button', class: 'link-button', onClick: () => go('/assignments') }, `‹ ${fa.academic.assignmentsTitle}`),
    pageHeader(assignment.title),
    suggestLink('assignment', assignment.id, go),
    card([
      h('div', { class: 'card__topline' }, statusBadge(label, kind)),
      assignment.description ? h('p', { class: 'keep-lines' }, assignment.description) : null,
      h('dl', { class: 'meta-list' },
        assignment.assignedAt ? h('div', {}, h('dt', {}, fa.academic.assignedAt), h('dd', {}, h('bdi', {}, formatDateTime(assignment.assignedAt)))) : null,
        assignment.dueAt ? h('div', {}, h('dt', {}, fa.academic.deadline), h('dd', {}, h('bdi', {}, formatDateTime(assignment.dueAt)))) : null,
      ),
      h('div', { class: 'row' },
        assignment.myStatus !== 'completed' ? h('button', { type: 'button', class: 'btn', onClick: async () => { await academicApi.setAssignmentState(assignment.id, 'in_progress'); go(`/assignments/${assignment.id}`); } }, fa.academic.markInProgress) : null,
        assignment.myStatus !== 'completed' ? h('button', { type: 'button', class: 'btn btn--quiet', onClick: async () => { await academicApi.setAssignmentState(assignment.id, 'completed'); go(`/assignments/${assignment.id}`); } }, fa.academic.markCompleted) : null,
      ),
    ]),
    fileList(assignment.files),
    ...related,
  );
}
