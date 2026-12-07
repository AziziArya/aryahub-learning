import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { academicApi } from '../../api/academic.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, sectionHeader } from './common.js';

export const title = fa.academic.subjectsTitle;

export async function render() {
  const { subjects } = await academicApi.subjects();
  if (!subjects.length) return h('div', { class: 'student-page stack' }, pageHeader(title, fa.academic.subjectsIntro), emptyState({ title: fa.academic.noSubjects, inline: true }));
  return h('div', { class: 'student-page stack' },
    pageHeader(title, fa.academic.subjectsIntro),
    h('div', { class: 'card-grid' }, subjects.map((subject) => card([
      h('h2', {}, subject.name),
      subject.description ? h('p', {}, subject.description) : null,
      subject.topics?.length ? h('div', { class: 'topic-list' },
        sectionHeader(fa.academic.topics),
        h('ul', {}, subject.topics.map((topic) => h('li', {}, topic.name)))
      ) : h('p', { class: 'meta' }, fa.academic.noSubjects),
    ])))
  );
}
