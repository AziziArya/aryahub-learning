import { h } from '../../core/dom.js';
import { fa } from '../../core/fa.js';
import { faNumber, formatDateTime } from '../../core/format.js';
import { quizApi } from '../../api/quiz.js';
import { gamificationApi } from '../../api/gamification.js';
import { emptyState } from '../../ui/feedback.js';
import { card, statusBadge } from './common.js';
import { optionText } from './quiz-common.js';
import { speakButton } from '../../ui/speak.js';

export const title = fa.quiz.result;

function review(item, index, language) {
  const correct = item.status === 'correct';
  return card([
    h('div', { class: 'card__topline' },
      statusBadge(`${fa.quiz.question} ${faNumber(index + 1)}`),
      statusBadge(correct ? fa.quiz.correct : item.status === 'unanswered' ? fa.quiz.unanswered : fa.quiz.toReview, correct ? 'ok' : 'warn'),
    ),
    h('h3', { dir: 'auto' }, item.prompt, ' ', speakButton(item.prompt, language)),
    item.answer?.text ? h('p', {}, h('strong', {}, `${fa.quiz.answerLabel}: `), h('bdi', {}, item.answer.text)) : null,
    item.options?.length ? h('ul', { class: 'review-options' }, item.options.map((o) => h('li', {
      class: `quiz-option ${o.correct === true ? 'quiz-option--correct' : o.selected ? 'quiz-option--review' : ''}`,
    }, h('span', { dir: 'auto' }, optionText(item, o)),
    o.selected ? statusBadge(fa.quiz.selectedLabel) : null,
    o.correct === true ? statusBadge(fa.quiz.correctOption, 'ok') : null))) : null,
    item.pairs ? h('ul', { class: 'review-options' }, item.pairs.map((pair) => h('li', { class: `quiz-option ${pair.right === undefined ? '' : pair.chosen === pair.right ? 'quiz-option--correct' : 'quiz-option--review'}` },
      h('span', { dir: 'auto' }, pair.left),
      h('span', { dir: 'auto' }, `${fa.quiz.pairChosen}: ${pair.chosen ?? '—'}`),
      pair.right !== undefined && pair.chosen !== pair.right ? h('span', { dir: 'auto' }, `${fa.quiz.correctOption}: ${pair.right}`) : null))) : null,
    item.yourOrder?.length ? h('div', {}, h('strong', {}, fa.quiz.yourOrderLabel), h('ol', {}, item.yourOrder.map((x) => h('li', { dir: 'auto' }, x)))) : null,
    item.correctOrder && !correct ? h('div', {}, h('strong', {}, fa.quiz.correctOrderLabel), h('ol', {}, item.correctOrder.map((x) => h('li', { dir: 'auto' }, x)))) : null,
    item.acceptedAnswers && !correct ? h('p', { dir: 'auto' }, h('strong', {}, `${fa.quiz.correctOption}: `), item.acceptedAnswers.join('، ')) : null,
    item.explanation ? h('p', { dir: 'auto' }, h('strong', {}, `${fa.quiz.explanationLabel}: `), item.explanation) : null,
  ]);
}

/** Badges the server awarded when this attempt was submitted (within a minute after it). */
async function newBadges(result) {
  try {
    const { badges } = await gamificationApi.badges();
    const at = new Date(result.submittedAt).getTime();
    return badges.filter((b) => b.earned && b.awardedAt && Math.abs(new Date(b.awardedAt).getTime() - at) < 60000);
  } catch { return []; }   // an extra: the result itself must still show
}

export async function render({ params, go }) {
  const { result } = await quizApi.result(params.id);
  const badges = await newBadges(result);
  const items = result.questions.map((item, index) => [item, index]);
  const right = items.filter(([item]) => item.status === 'correct');
  const rest = items.filter(([item]) => item.status !== 'correct');
  const group = (heading, list, emptyText) => h('section', { class: 'section' }, h('h2', {}, `${heading} (${faNumber(list.length)})`),
    list.length ? h('div', { class: 'stack' }, list.map(([item, index]) => review(item, index, result.language))) : emptyState({ title: emptyText, inline: true }));

  return h('div', { class: 'student-page stack quiz-result' },
    h('a', { class: 'link-button back-link', href: `#/quizzes/${result.quizId}` }, `‹ ${fa.quiz.backToQuiz}`),
    h('h1', {}, fa.quiz.result),
    card([
      h('div', { class: 'score-ring' },
        h('div', { class: 'ring', role: 'img', 'aria-label': `${fa.quiz.yourScore}: ${faNumber(result.percentage)}٪`, vars: { '--progress': `${result.percentage}%` } },
          h('div', { class: 'ring__inner' }, h('span', { class: 'ring__value' }, `${faNumber(result.percentage, { maximumFractionDigits: 0 })}٪`))),
        h('div', {},
          h('p', { class: 'next-step__name' }, `${fa.quiz.score}: ${faNumber(result.score)} ${fa.quiz.of} ${faNumber(result.maxScore)}`),
          h('div', { class: 'card__topline' },
            result.passed === null ? null : statusBadge(result.passed ? fa.quiz.passed : fa.quiz.notYet, result.passed ? 'ok' : 'warn'),
            result.timedOut ? statusBadge(fa.quiz.timedOut, 'warn') : null),
          h('p', { class: 'meta' }, h('bdi', {}, formatDateTime(result.submittedAt))))),
    ], 'card--ribbon'),
    ...badges.map((b) => h('div', { class: 'alert alert--ok', role: 'status' },
      h('p', { class: 'alert__title' }, `${fa.quiz.newBadge}: ${fa.badges.catalog[b.code]?.name ?? b.name}`),
      h('p', {}, fa.badges.catalog[b.code]?.description ?? b.description))),
    result.answersRevealed === false ? h('p', { class: 'alert' }, fa.quiz.correctAnswerHidden) : null,
    group(fa.quiz.correct, right, fa.quiz.noneCorrect),
    group(fa.quiz.toReview, rest, fa.quiz.noneToReview),
    result.answersRevealed === false ? null : h('a', { class: 'btn', href: `#/review?scope=quiz&quizId=${result.quizId}` }, fa.quiz.flashcards),
    h('button', { type: 'button', class: 'btn btn--quiet', onClick: () => go(`/quizzes/${result.quizId}/history`) }, fa.quiz.historyTitle),
  );
}
