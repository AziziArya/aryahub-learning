import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { quizApi } from '../../api/quiz.js';
import { pageHeader, card, statusBadge } from './common.js';

export const title = fa.quiz.result;

function answerText(item, option) {
  return item.options?.find((x) => x.id === option)?.text ?? option;
}

export async function render({ params, go }) {
  const { result } = await quizApi.result(params.id);
  const outcome = result.passed === null ? null : (result.passed ? [fa.quiz.passed, 'ok'] : [fa.quiz.failed, 'bad']);
  const summary = [
    h('div', { class: 'stats-grid' },
      h('div', { class: 'stat-card card' }, h('p', { class: 'stat-card__label' }, fa.quiz.score), h('strong', { class: 'stat-card__value' }, `${result.score} / ${result.maxScore}`)),
      h('div', { class: 'stat-card card' }, h('p', { class: 'stat-card__label' }, fa.quiz.percentage), h('strong', { class: 'stat-card__value' }, `${result.percentage}٪`)),
      h('div', { class: 'stat-card card' }, h('p', { class: 'stat-card__label' }, fa.quiz.correct), h('strong', { class: 'stat-card__value' }, String(result.correct))),
      h('div', { class: 'stat-card card' }, h('p', { class: 'stat-card__label' }, fa.quiz.unanswered), h('strong', { class: 'stat-card__value' }, String(result.unanswered))),
    ),
  ];

  const reviews = result.questions.map((item, index) => {
    const selected = item.answer?.optionIds ?? [];
    const selectedText = selected.map((id) => answerText(item, id)).join('، ');
    return card([
      h('div', { class: 'card__topline' },
        statusBadge(`${fa.quiz.question} ${index + 1}`, 'info'),
        statusBadge(item.status === 'correct' ? fa.quiz.correct : item.status === 'incorrect' ? fa.quiz.incorrect : fa.quiz.unanswered,
          item.status === 'correct' ? 'ok' : item.status === 'incorrect' ? 'bad' : 'warn'),
      ),
      h('h3', {}, item.prompt),
      selectedText ? h('p', {}, h('strong', {}, `${fa.quiz.answerLabel}: `), selectedText) : null,
      item.answer?.text ? h('p', {}, h('strong', {}, `${fa.quiz.answerLabel}: `), item.answer.text) : null,
      item.options?.length ? h('ul', { class: 'plain-list' }, item.options.map((o) => h('li', { class: o.correct === true ? 'quiz-review__correct' : '' }, `${o.text}${o.selected ? ` ← ${fa.quiz.selectedLabel}` : ''}`))) : null,
      item.explanation ? h('p', {}, h('strong', {}, `${fa.quiz.explanationLabel}: `), item.explanation) : null,
    ]);
  });

  return h('div', { class: 'student-page stack quiz-result' },
    h('button', { type: 'button', class: 'link-button back-link', onClick: () => go(`/quizzes/${result.quizId}`) }, `‹ ${fa.quiz.backToQuiz}`),
    pageHeader(fa.quiz.result),
    card([
      h('div', { class: 'card__topline' },
        outcome ? statusBadge(outcome[0], outcome[1]) : null,
        result.timedOut ? statusBadge(fa.quiz.timedOut, 'warn') : null,
      ),
      h('p', { class: 'meta' }, h('bdi', {}, result.submittedAt)),
    ]),
    ...summary,
    h('section', { class: 'section' },
      h('div', { class: 'section-header' }, h('h2', {}, fa.quiz.review),
        h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(`/quizzes/${result.quizId}/history`) }, fa.quiz.historyTitle)),
      ...reviews,
    ),
  );
}
