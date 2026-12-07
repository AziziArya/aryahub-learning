import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber } from '../../core/format.js';
import { quizApi } from '../../api/quiz.js';
import { emptyState } from '../../ui/feedback.js';
import { pageHeader, card, statusBadge } from './common.js';

export const title = fa.quiz.listTitle;

function itemCard(item, go) {
  const typeLabel = item.type === 'community' ? fa.quiz.community : fa.quiz.official;
  return card([
    h('div', { class: 'card__topline' },
      statusBadge(typeLabel, 'info'),
      item.difficulty ? statusBadge(fa.quiz.difficulty[item.difficulty] ?? item.difficulty) : null,
    ),
    h('h2', {}, h('a', {
      href: `#/quizzes/${encodeURIComponent(item.id)}`,
      onClick: (e) => { e.preventDefault(); go(`/quizzes/${item.id}`); },
    }, item.title)),
    item.description ? h('p', {}, item.description) : null,
    h('p', { class: 'meta' },
      `${faNumber(item.questionCount)} ${fa.quiz.questions}`,
      item.estimatedMinutes !== null && item.estimatedMinutes !== undefined ? ` · ${faNumber(item.estimatedMinutes)} ${fa.academic.minutes}` : '',
    ),
    item.openAttemptId
      ? h('button', { type: 'button', class: 'btn', onClick: () => go(`/attempts/${item.openAttemptId}`) }, fa.quiz.continue)
      : h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(`/quizzes/${item.id}`) }, fa.quiz.openQuiz),
  ]);
}

export async function render({ query, go }) {
  const { quizzes } = await quizApi.list(query);
  return h('div', { class: 'student-page stack' },
    pageHeader(title, fa.quiz.quizzesIntro),
    h('p', {}, h('a', { class: 'btn', href: '#/quiz-ai' }, fa.quiz.makeWithAi)),
    quizzes?.length ? h('div', { class: 'card-grid' }, quizzes.map((x) => itemCard(x, go)))
      : emptyState({ title: fa.quiz.noQuizzes, inline: true }),
  );
}
